<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Cache\CacheInterface;
use Pbatis\Connection;
use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\Exception\OptimisticLockException;
use Pbatis\Orm\Interceptor\SessionInterceptor;
use Pbatis\Orm\Tenant\TenantContext;
use Pbatis\Schema\Column;
use Pbatis\Schema\Table;
use Pbatis\Sql\Delete;
use Pbatis\Sql\Insert;
use Pbatis\Sql\ProcedureCall;
use Pbatis\Sql\Select;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\Update;

/**
 * 会话：Unit of Work + 一级缓存 + 关系加载。
 *
 * <p>对应 PyBatis 的 {@code Session}：{@code add()} / {@code commit()} / {@code get()} /
 * {@code query()}。</p>
 */
class Session
{
    /** 二级缓存：单条列表结果的最大缓存行数（超过则不缓存，避免大结果占用内存）。 */
    private const CACHE_MAX_ROWS = 1000;

    /** @var array<int, object> 待插入 */
    private array $inserts = [];

    /** @var array<int, object> 待更新 */
    private array $updates = [];

    /** @var array<int, object> 待删除 */
    private array $deletes = [];

    /** @var array<int, array<string, mixed>> 原值快照 */
    private array $snapshots = [];

    /** @var array<class-string, array<string, object>> 一级缓存 */
    private array $identityMap = [];

    private ?Connection $connection = null;
    private ?Connection $readConnection = null;
    private bool $inTransaction = false;
    private bool $closed = false;

    /** @var SessionInterceptor[] */
    private array $interceptors = [];

    /**
     * @param SessionInterceptor[] $interceptors 会话拦截器
     */
    public function __construct(
        private Engine $engine,
        private MetadataRegistry $registry,
        array $interceptors = [],
    ) {
        $this->interceptors = $interceptors;
    }

    /** 注册拦截器。 */
    /** @deprecated 用 {@see addInterceptor()} 代替。 */
    public function add_interceptor(mixed ...$args): self
    {
        return $this->addInterceptor(...$args);
    }

    public function addInterceptor(SessionInterceptor $interceptor): self
    {
        $this->interceptors[] = $interceptor;
        return $this;
    }

    /** @return SessionInterceptor[] */
    public function getInterceptors(): array
    {
        return $this->interceptors;
    }

    public function getEngine(): Engine
    {
        return $this->engine;
    }

    public function getRegistry(): MetadataRegistry
    {
        return $this->registry;
    }

    // ---------- 写 ----------

    /**
     * 注册新实体（待 flush 时 INSERT）。
     *
     * @template T of object
     * @param T $entity
     * @return T
     */
    public function add(object $entity): object
    {
        $metadata = $this->registry->metadataFor($entity::class);
        $entity->bindSession($this);

        $primaryKey = $this->primaryKeyValue($metadata, $entity);
        if ($primaryKey !== null) {
            $existing = $this->identity_map_get($entity::class, $primaryKey);
            if ($existing !== null) {
                return $existing;
            }
        }

        // 级联：先处理「父」（多对一），保证外键指向的行先落库
        $this->cascade_parents($entity, $metadata);
        $this->inserts[spl_object_id($entity)] = $entity;
        // 再处理「子」（一对多）
        $this->cascade_children($entity, $metadata);
        return $entity;
    }

    /** 标记删除（待 flush 时 DELETE）。 */
    public function delete(object $entity): void
    {
        $metadata = $this->registry->metadataFor($entity::class);
        $entity->bindSession($this);
        $objectId = spl_object_id($entity);
        unset($this->inserts[$objectId], $this->updates[$objectId]);
        $this->deletes[$objectId] = $entity;
    }

    /** 级联：多对一的父对象、多对多的目标对象（都需先于宿主落库）。 */
    private function cascade_parents(object $entity, EntityMetadata $metadata): void
    {
        foreach ($metadata->relationships as $relationship) {
            $isParent = $relationship->kind === RelationshipMetadata::MANY_TO_ONE
                || $relationship->kind === RelationshipMetadata::MANY_TO_MANY;
            if (!$isParent || !$relationship->cascade) {
                continue;
            }
            $value = $this->relationship_value($entity, $relationship);
            if (is_array($value) || $value instanceof \Traversable) {
                foreach ($value as $item) {
                    if (is_object($item)) {
                        $this->add($item);
                    }
                }
            } elseif (is_object($value)) {
                $this->add($value);
            }
        }
    }

    /** 级联：一对多的子对象、多对多的目标对象。 */
    private function cascade_children(object $entity, EntityMetadata $metadata): void
    {
        foreach ($metadata->relationships as $relationship) {
            if ($relationship->kind !== RelationshipMetadata::ONE_TO_MANY || !$relationship->cascade) {
                continue;
            }
            $value = $this->relationship_value($entity, $relationship);
            if (is_array($value) || $value instanceof \Traversable) {
                foreach ($value as $item) {
                    if (is_object($item)) {
                        // 反向关联：子对象的「多对一」指回父对象，外键才能自动同步
                        if ($relationship->mappedBy !== null) {
                            $this->set_back_reference($item, $relationship->mappedBy, $entity);
                        }
                        $this->add($item);
                    }
                }
            }
        }
    }

    /** 设置子对象上的反向关联（已存在则不覆盖）。 */
    private function set_back_reference(object $child, string $property, object $owner): void
    {
        $reflection = PropertyAccessor::property($child, $property);
        if ($reflection === null) {
            return;
        }
        if ($reflection->isInitialized($child) && $reflection->getValue($child) !== null) {
            return;
        }
        $reflection->setValue($child, $owner);
    }

    /** 读取关系当前值（未加载时返回 null / 空数组）。 */
    private function relationship_value(object $entity, RelationshipMetadata $relationship): mixed
    {
        $reflection = PropertyAccessor::property($entity, $relationship->property);
        if ($reflection === null || !$reflection->isInitialized($entity)) {
            return null;
        }
        return $reflection->getValue($entity);
    }

    /** 立即把待处理变更写入数据库。 */
    public function flush(): void
    {
        foreach (array_keys($this->inserts) as $objectId) {
            $entity = $this->inserts[$objectId];
            $this->do_insert($this->connectionFor($entity), $entity);
            unset($this->inserts[$objectId]);
        }
        foreach (array_keys($this->updates) as $objectId) {
            $entity = $this->updates[$objectId];
            $this->do_update($this->connectionFor($entity), $entity);
            $this->snapshots[$objectId] = $this->snapshot($entity);
        }
        foreach (array_keys($this->deletes) as $objectId) {
            $entity = $this->deletes[$objectId];
            $this->do_delete($this->connectionFor($entity), $entity);
            unset($this->deletes[$objectId]);
        }
    }

    /**
     * 选择实体的写入连接。
     *
     * <p>默认所有写入都走主库连接；分片会话会按实体的分片键路由到对应分片。</p>
     */
    /** @deprecated 用 {@see connectionFor()} 代替。 */
    public function connection_for(mixed ...$args): Connection
    {
        return $this->connectionFor(...$args);
    }

    public function connectionFor(?object $entity = null): Connection
    {
        return $this->connection();
    }

    /**
     * 重置会话的连接状态（克隆出独立会话时使用）。
     */
    protected function resetConnectionState(): void
    {
        $this->connection = null;
        $this->readConnection = null;
    }

    /**
     * 批量操作使用的连接。
     *
     * <p>分片会话下：带实体时按实体分片路由；不带实体（mapping 级批量）时
     * 必须先固定分片，否则拒绝执行——避免数据写到错误的库。</p>
     */
    /** @deprecated 用 {@see bulkConnectionFor()} 代替。 */
    public function bulk_connection_for(mixed ...$args): Connection
    {
        return $this->bulkConnectionFor(...$args);
    }

    public function bulkConnectionFor(?object $entity = null): Connection
    {
        return $this->connectionFor($entity);
    }

    /**
     * 批量写入时的分组键：同组实体必须落在同一个连接上。
     *
     * <p>默认不分组（同一连接）；分片会话按分片 ID 分组。</p>
     */
    /** @deprecated 用 {@see bulkGroupKey()} 代替。 */
    public function bulk_group_key(mixed ...$args): string
    {
        return $this->bulkGroupKey(...$args);
    }

    public function bulkGroupKey(object $entity): string
    {
        return '';
    }

    /** 提交事务。 */
    public function commit(): void
    {
        try {
            $this->flush();
            if ($this->inTransaction && $this->connection !== null) {
                $this->connection->commit();
                $this->inTransaction = false;
            }
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /** 回滚事务并清空待写队列。 */
    public function rollback(): void
    {
        if ($this->inTransaction && $this->connection !== null) {
            $this->connection->rollback();
        }
        $this->inTransaction = false;
        $this->inserts = [];
        $this->updates = [];
        $this->deletes = [];
        $this->snapshots = [];
        $this->identityMap = [];
    }

    /** 开启事务。 */
    public function begin(): void
    {
        if ($this->inTransaction) {
            return;
        }
        $this->connection()->begin();
        $this->inTransaction = true;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    // ---------- 读 ----------

    /** 按主键查找（先查一级缓存）。 */
    public function get(string $entityClass, mixed $id): ?object
    {
        $metadata = $this->registry->metadataFor($entityClass);
        $primaryKey = $metadata->getSinglePrimaryKey();
        if ($primaryKey === null) {
            throw PbatisException::mappingError('复合主键实体请使用 find_by_key：' . $entityClass);
        }
        $cached = $this->identity_map_get($entityClass, $id);
        if ($cached !== null) {
            return $cached;
        }
        $table = $this->tableOf($metadata);

        // 二级缓存：跨会话共享，缓存原始行（命中后重新组装实体）
        $cache = $this->cache_backend($metadata);
        $cacheKey = $cache === null
            ? null
            : $this->cache_key('byid', $entityClass, [$primaryKey->column => $id]);
        if ($cache !== null && $cacheKey !== null) {
            $row = $cache->get($table->getName(), $cacheKey);
            if (is_array($row)) {
                return $row === [] ? null : $this->hydrate($metadata, $row);
            }
        }

        $select = $this->entitySelect($metadata)
            ->where($table->column($primaryKey->column)->eq($id));
        $softDelete = $this->softDeleteCondition($metadata, $table);
        if ($softDelete !== null) {
            $select->where($softDelete);
        }
        $tenant = $this->tenantCondition($metadata, $table);
        if ($tenant !== null) {
            $select->where($tenant);
        }
        $result = $this->executeRead($select);
        $row = $result->first();
        if ($cache !== null && $cacheKey !== null) {
            $cache->set($table->getName(), $cacheKey, $row ?? []);
        }
        if ($row === null) {
            return null;
        }
        return $this->hydrate($metadata, $row);
    }

    /**
     * 按主键查找（支持复合主键）。
     *
     * <pre>{@code
     * $session->findByKey(OrderLine::class, ['order_id' => 1, 'sku' => 'A-1']);
     * }</pre>
     *
     * @param array $key 属性名或列名 → 值
     */
    /** @deprecated 用 {@see findByKey()} 代替。 */
    public function find_by_key(mixed ...$args): ?object
    {
        return $this->findByKey(...$args);
    }

    public function findByKey(string $entityClass, array $key): ?object
    {
        $metadata = $this->registry->metadataFor($entityClass);
        $table = $this->tableOf($metadata);
        $conditions = [];
        $values = [];
        foreach ($metadata->getPrimaryKeyColumns() as $column) {
            if (array_key_exists($column->property, $key)) {
                $value = $key[$column->property];
            } elseif (array_key_exists($column->column, $key)) {
                $value = $key[$column->column];
            } else {
                throw PbatisException::argumentError(
                    '缺少主键列 ' . $column->column . ' 的值：' . $entityClass);
            }
            $values[] = $value;
            $conditions[] = $table->column($column->column)->eq($value);
        }
        if ($conditions === []) {
            throw PbatisException::mappingError('实体没有主键：' . $entityClass);
        }
        $identity = $this->identity_key(implode('#', array_map(
            static fn (mixed $v): string => is_scalar($v) ? (string) $v : md5(serialize($v)),
            $values
        )));
        $cached = $this->identityMap[$entityClass][$identity] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $select = $this->entitySelect($metadata);
        foreach ($conditions as $condition) {
            $select->where($condition);
        }
        $softDelete = $this->softDeleteCondition($metadata, $table);
        if ($softDelete !== null) {
            $select->where($softDelete);
        }
        $tenant = $this->tenantCondition($metadata, $table);
        if ($tenant !== null) {
            $select->where($tenant);
        }
        // 二级缓存：复合主键按「键值组合」缓存
        $cache = $this->cache_backend($metadata);
        $cacheKey = $cache === null
            ? null
            : $this->cache_key('bykey', $entityClass, $values);
        if ($cache !== null && $cacheKey !== null) {
            $row = $cache->get($table->getName(), $cacheKey);
            if (is_array($row)) {
                return $row === [] ? null : $this->hydrate($metadata, $row);
            }
        }

        $row = $this->executeRead($select)->first();
        if ($cache !== null && $cacheKey !== null) {
            $cache->set($table->getName(), $cacheKey, $row ?? []);
        }
        if ($row === null) {
            return null;
        }
        return $this->hydrate($metadata, $row);
    }

    /**
     * 构造实体查询：JOINED 子类自动 JOIN 根表，子类自动附加鉴别器条件。
     */
    /** @deprecated 用 {@see entitySelect()} 代替。 */
    public function entity_select(mixed ...$args): Select
    {
        return $this->entitySelect(...$args);
    }

    public function entitySelect(EntityMetadata $metadata): Select
    {
        $table = $this->tableOf($metadata);
        $select = (new Select())->selectFrom($table);
        if ($metadata->isJoined() && !$metadata->isInheritanceRoot()) {
            $physical = $metadata->physicalTables();
            $childTable = $physical[$metadata->tableName] ?? null;
            $primaryKey = $metadata->getSinglePrimaryKey();
            if ($childTable !== null && $primaryKey !== null) {
                $select->join(
                    $childTable,
                    $table->column($primaryKey->column)->eq($childTable->column($primaryKey->column))
                );
            }
        }
        $discriminator = $this->discriminatorCondition($metadata, $table);
        if ($discriminator !== null) {
            $select->where($discriminator);
        }
        return $select;
    }

    /** 鉴别器过滤条件。 */
    /** @deprecated 用 {@see discriminatorCondition()} 代替。 */
    public function discriminator_condition(mixed ...$args): ?SqlElement
    {
        return $this->discriminatorCondition(...$args);
    }

    public function discriminatorCondition(EntityMetadata $metadata, Table $table): ?SqlElement
    {
        $column = $metadata->discriminatorColumn;
        if ($column === null || $metadata->discriminatorValue === null) {
            return null;
        }
        return $table->column($column->column)->eq($metadata->discriminatorValue);
    }

    /** 查询门面。 */
    public function query(string $entityClass): Query
    {
        return new Query($this, $entityClass);
    }

    /**
     * 批量持久化门面。
     *
     * <p>提供 {@code bulk_insert} / {@code bulk_insert_with_ids} / {@code bulk_update}：
     * 把多行合并成少量 SQL 执行，避免逐条往返。</p>
     */
    public function bulk(): BulkOperation
    {
        return new BulkOperation($this);
    }

    /**
     * 批量插入（多值 INSERT）。
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 每行为「属性名 => 值」
     * @return int 受影响行数
     */
    /** @deprecated 用 {@see bulkInsert()} 代替。 */
    public function bulk_insert(mixed ...$args): int
    {
        return $this->bulkInsert(...$args);
    }

    public function bulkInsert(string $entityClass, array $rows): int
    {
        return $this->bulk()->insert($entityClass, $rows);
    }

    /**
     * 批量插入并回填自增主键。
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 每行为「属性名 => 值」
     * @return array<int, mixed> 与入参同序的新生成主键
     */
    /** @deprecated 用 {@see bulkInsertWithIds()} 代替。 */
    public function bulk_insert_with_ids(mixed ...$args): array
    {
        return $this->bulkInsertWithIds(...$args);
    }

    public function bulkInsertWithIds(string $entityClass, array $rows): array
    {
        return $this->bulk()->insertWithIds($entityClass, $rows);
    }

    /**
     * 批量更新（按主键定位，合并为 CASE WHEN UPDATE）。
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 每行须含全部主键属性
     * @return int 受影响行数
     */
    /** @deprecated 用 {@see bulkUpdate()} 代替。 */
    public function bulk_update(mixed ...$args): int
    {
        return $this->bulkUpdate(...$args);
    }

    public function bulkUpdate(string $entityClass, array $rows): int
    {
        return $this->bulk()->update($entityClass, $rows);
    }

    /**
     * 批量保存实体：有主键的更新，无主键的插入。
     *
     * @param object[] $entities 待保存的实体
     * @return int 受影响行数
     */
    /** @deprecated 用 {@see bulkSave()} 代替。 */
    public function bulk_save(mixed ...$args): int
    {
        return $this->bulkSave(...$args);
    }

    public function bulkSave(array $entities): int
    {
        return $this->bulk()->save($entities);
    }

    /**
     * 批量保存实体并返回各实体主键（与入参同序）。
     *
     * @param object[] $entities 待保存的实体
     * @return array<int, mixed> 主键值列表
     */
    /** @deprecated 用 {@see bulkSaveAndGetIds()} 代替。 */
    public function bulk_save_and_get_ids(mixed ...$args): array
    {
        return $this->bulkSaveAndGetIds(...$args);
    }

    public function bulkSaveAndGetIds(array $entities): array
    {
        return $this->bulk()->saveAndGetIds($entities);
    }

    /**
     * 批量删除实体。
     *
     * @param object[] $entities 待删除的实体（须含主键值）
     * @return int 受影响行数
     */
    /** @deprecated 用 {@see bulkRemove()} 代替。 */
    public function bulk_remove(mixed ...$args): int
    {
        return $this->bulkRemove(...$args);
    }

    public function bulkRemove(array $entities): int
    {
        return $this->bulk()->remove($entities);
    }

    /**
     * 为批量插入准备实体：绑定会话、同步外键、填充托管列，返回列名 => 值。
     *
     * @return array<string, mixed> 列名 => 值
     */
    /** @deprecated 用 {@see prepareEntityInsert()} 代替。 */
    public function prepare_entity_insert(mixed ...$args): array
    {
        return $this->prepareEntityInsert(...$args);
    }

    public function prepareEntityInsert(object $entity, EntityMetadata $metadata): array
    {
        $entity->bindSession($this);
        $this->sync_foreign_keys($entity, $metadata);
        $this->prepare_insert_fields($entity, $metadata);
        return $this->insert_values($entity, $metadata);
    }

    /**
     * 登记已持久化的实体：写入一级缓存与快照。
     */
    /** @deprecated 用 {@see registerPersisted()} 代替。 */
    public function register_persisted(mixed ...$args): void
    {
        $this->registerPersisted(...$args);
    }

    public function registerPersisted(object $entity, EntityMetadata $metadata): void
    {
        $objectId = spl_object_id($entity);
        $this->snapshots[$objectId] = $this->snapshot($entity);
        $this->updates[$objectId] = $entity;
        $key = $this->primaryKeyValue($metadata, $entity);
        if ($key !== null) {
            $this->identity_map_put($entity::class, $key, $entity);
        }
    }

    /** 由框架托管的列（版本号 / 审计列），不参与脏检查。 */
    /** @deprecated 用 {@see isManagedColumn()} 代替。 */
    public function is_managed_column(mixed ...$args): bool
    {
        return $this->isManagedColumn(...$args);
    }

    public function isManagedColumn(EntityMetadata $metadata, ColumnMetadata $column): bool
    {
        foreach ([
            $metadata->versionColumn,
            $metadata->createdAtColumn,
            $metadata->updatedAtColumn,
            $metadata->tenantColumn,
        ] as $managed) {
            if ($managed !== null && $managed->property === $column->property) {
                return true;
            }
        }
        return false;
    }

    /** 执行原生语句。 */
    public function execute(SqlElement $statement): \Pbatis\Result
    {
        return $this->connection()->execute($statement);
    }

    // ---------- 二级缓存 ----------

    /**
     * 执行实体查询并使用二级缓存。
     *
     * <p>缓存的是<strong>原始行数组</strong>，命中后重新组装实体，
     * 因此多个会话之间不会共享同一个可变对象。</p>
     *
     * <p>事务内不缓存；JOINED 继承跨多表不缓存。</p>
     */
    /** @deprecated 用 {@see executeCached()} 代替。 */
    public function execute_cached(mixed ...$args): \Pbatis\Result
    {
        return $this->executeCached(...$args);
    }

    public function executeCached(EntityMetadata $metadata, Select $select): \Pbatis\Result
    {
        $cache = $this->cache_backend($metadata);
        if ($cache === null) {
            return $this->executeRead($select);
        }
        $key = $this->list_cache_key($metadata, $select);
        if ($key === null) {
            return $this->executeRead($select);
        }
        $namespace = $this->tableOf($metadata)->getName();
        $cached = $cache->get($namespace, $key);
        if (is_array($cached)) {
            $columnNames = $cached === [] ? [] : array_keys($cached[0]);
            return new \Pbatis\Result($columnNames, $cached, count($cached));
        }
        $result = $this->executeRead($select);
        $rows = $result->all();
        if (count($rows) <= self::CACHE_MAX_ROWS) {
            $cache->set($namespace, $key, $rows);
        }
        return $result;
    }

    /**
     * 二级缓存后端（不可用时返回 null）。
     *
     * <p>事务内不读写缓存（避免未提交的中间状态污染其他会话）；
     * JOINED 继承涉及多张表，整表失效边界复杂，同样不缓存。</p>
     */
    private function cache_backend(EntityMetadata $metadata): ?CacheInterface
    {
        $cache = $this->engine->getCache();
        if ($cache === null || $this->inTransaction) {
            return null;
        }
        if ($metadata->isJoined()) {
            return null;
        }
        return $cache;
    }

    /**
     * 构造缓存键：类型 + 实体类 + 租户 + 负载哈希。
     *
     * <p>实体类参与键计算，避免单表继承下不同子类互相串数据；
     * 租户参与键计算，避免多租户串数据。</p>
     */
    private function cache_key(string $kind, string $entityClass, array $payload): string
    {
        return $kind . '|' . $entityClass . '|' . $this->tenant_key_part() . '|' . md5(serialize($payload));
    }

    /** 列表查询缓存键：基于编译后的 SQL 与绑定参数。 */
    private function list_cache_key(EntityMetadata $metadata, Select $select): ?string
    {
        try {
            $compiled = $this->engine->getCompiler()->compile($select);
        } catch (\Throwable) {
            return null;
        }
        $hash = md5($compiled->sql . "\n" . serialize($compiled->getValues()));
        return 'list|' . $metadata->entityClass . '|' . $this->tenant_key_part() . '|' . $hash;
    }

    /** 租户标识在缓存键中的表示。 */
    private function tenant_key_part(): string
    {
        $tenant = TenantContext::get();
        if ($tenant === null) {
            return '-';
        }
        return is_scalar($tenant) ? (string) $tenant : md5(serialize($tenant));
    }

    /**
     * 批量预加载关系（消除 N+1）。
     *
     * <p>一次 IN 查询取回所有实体的关系对象，再按外键回填。</p>
     *
     * @param object[] $owners
     */
    /** @deprecated 用 {@see loadRelationshipsBatch()} 代替。 */
    public function load_relationships_batch(mixed ...$args): void
    {
        $this->loadRelationshipsBatch(...$args);
    }

    public function loadRelationshipsBatch(array $owners, string $property): void
    {
        if ($owners === []) {
            return;
        }
        $metadata = $this->registry->metadataFor($owners[0]::class);
        $relationship = $metadata->getRelationship($property);
        if ($relationship === null) {
            throw PbatisException::mappingError('实体 ' . $metadata->entityClass . ' 没有关系 ' . $property);
        }
        match ($relationship->kind) {
            RelationshipMetadata::MANY_TO_ONE => $this->batch_to_one($owners, $metadata, $relationship),
            RelationshipMetadata::ONE_TO_MANY => $this->batch_to_many($owners, $metadata, $relationship),
            RelationshipMetadata::MANY_TO_MANY => $this->batch_many_to_many($owners, $metadata, $relationship),
            default => null,
        };
    }

    /** 批量加载「多对一」。 */
    private function batch_to_one(array $owners, EntityMetadata $metadata, RelationshipMetadata $relationship): void
    {
        $foreignKey = $this->foreign_key_column($metadata, $relationship);
        $columnMeta = $metadata->findColumn($foreignKey);
        if ($columnMeta === null) {
            return;
        }
        $targetMeta = $this->registry->metadataFor($relationship->target);
        $targetPrimaryKey = $targetMeta->getSinglePrimaryKey();
        if ($targetPrimaryKey === null) {
            return;
        }
        $ids = [];
        foreach ($owners as $owner) {
            $value = $this->propertyValue($owner, $columnMeta->property);
            if ($value !== null) {
                $ids[] = $value;
            }
        }
        if ($ids === []) {
            return;
        }
        $targetTable = $this->tableOf($targetMeta);
        $result = $this->executeRead(
            (new Select())->selectFrom($targetTable)
                ->where($targetTable->column($targetPrimaryKey->column)->in(array_values(array_unique($ids))))
        );
        $map = [];
        foreach ($result->all() as $row) {
            $target = $this->hydrate($targetMeta, $row);
            $map[(string) $row[$targetPrimaryKey->column]] = $target;
        }
        foreach ($owners as $owner) {
            $value = $this->propertyValue($owner, $columnMeta->property);
            if ($value === null) {
                continue;
            }
            $target = $map[(string) $value] ?? null;
            if ($target !== null) {
                $this->setPropertyValue($owner, $relationship->property, $target);
            }
        }
    }

    /** 批量加载「一对多」。 */
    private function batch_to_many(array $owners, EntityMetadata $metadata, RelationshipMetadata $relationship): void
    {
        $ownerPrimaryKey = $metadata->getSinglePrimaryKey();
        if ($ownerPrimaryKey === null) {
            return;
        }
        $targetMeta = $this->registry->metadataFor($relationship->target);
        $targetRelationship = $targetMeta->getRelationship($relationship->mappedBy ?? '');
        if ($targetRelationship === null) {
            return;
        }
        $foreignKeyColumn = $this->foreign_key_column($targetMeta, $targetRelationship);
        $ids = [];
        foreach ($owners as $owner) {
            $value = $this->propertyValue($owner, $ownerPrimaryKey->property);
            if ($value !== null) {
                $ids[] = $value;
            }
        }
        if ($ids === []) {
            return;
        }
        $targetTable = $this->tableOf($targetMeta);
        $select = (new Select())->selectFrom($targetTable)
            ->where($targetTable->column($foreignKeyColumn)->in(array_values(array_unique($ids))));
        $this->apply_order_by($select, $targetMeta, $relationship->orderBy);
        $result = $this->executeRead($select);
        $groups = [];
        foreach ($result->all() as $row) {
            $target = $this->hydrate($targetMeta, $row);
            $groups[(string) $row[$foreignKeyColumn]][] = $target;
        }
        foreach ($owners as $owner) {
            $value = $this->propertyValue($owner, $ownerPrimaryKey->property);
            $this->setPropertyValue(
                $owner,
                $relationship->property,
                $value === null ? [] : ($groups[(string) $value] ?? [])
            );
        }
    }

    /** 批量加载「多对多」。 */
    private function batch_many_to_many(array $owners, EntityMetadata $metadata, RelationshipMetadata $relationship): void
    {
        $ownerPrimaryKey = $metadata->getSinglePrimaryKey();
        if ($ownerPrimaryKey === null) {
            return;
        }
        $ids = [];
        foreach ($owners as $owner) {
            $value = $this->propertyValue($owner, $ownerPrimaryKey->property);
            if ($value !== null) {
                $ids[] = $value;
            }
        }
        if ($ids === []) {
            return;
        }
        $targetMeta = $this->registry->metadataFor($relationship->target);
        $targetPrimaryKey = $targetMeta->getSinglePrimaryKey();
        if ($targetPrimaryKey === null) {
            return;
        }
        $targetTable = $this->tableOf($targetMeta);
        $joinTable = new Table($relationship->joinTable ?? '');
        $joinTable->appendColumn(new Column(
            $relationship->joinColumns ?? '',
            new \Pbatis\Types\IntegerType()
        ));
        $joinTable->appendColumn(new Column(
            $relationship->inverseJoinColumns ?? '',
            new \Pbatis\Types\IntegerType()
        ));
        $select = (new Select())
            ->select($targetTable->column($targetPrimaryKey->column)->label('__fk__'))
            ->selectFrom($targetTable)
            ->join($joinTable, $joinTable->column($relationship->inverseJoinColumns ?? '')
                ->eq($targetTable->column($targetPrimaryKey->column)))
            ->where($joinTable->column($relationship->joinColumns ?? '')->in(array_values(array_unique($ids))));
        $result = $this->executeRead($select);
        $groups = [];
        foreach ($result->all() as $row) {
            $ownerId = (string) $row['__fk__'];
            $targetId = $row[$targetPrimaryKey->column];
            $target = $this->get($relationship->target, $targetId);
            if ($target !== null) {
                $groups[$ownerId][] = $target;
            }
        }
        foreach ($owners as $owner) {
            $value = $this->propertyValue($owner, $ownerPrimaryKey->property);
            $this->setPropertyValue(
                $owner,
                $relationship->property,
                $value === null ? [] : ($groups[(string) $value] ?? [])
            );
        }
    }

    /** 刷新实体：用数据库最新状态覆盖当前值。 */
    public function refresh(object $entity): object
    {
        $metadata = $this->registry->metadataFor($entity::class);
        $table = $this->tableOf($metadata);
        $select = (new Select())->selectFrom($table);
        foreach ($this->primary_key_conditions($metadata, $table, $entity) as $condition) {
            $select->where($condition);
        }
        $tenant = $this->tenantCondition($metadata, $table);
        if ($tenant !== null) {
            $select->where($tenant);
        }
        $row = $this->connection()->execute($select)->first();
        if ($row === null) {
            return $entity;
        }
        foreach ($metadata->columns as $column) {
            if (array_key_exists($column->column, $row)) {
                $this->setPropertyValue(
                    $entity,
                    $column->property,
                    $this->assign_value($entity, $column, $row[$column->column])
                );
            }
        }
        $this->snapshots[spl_object_id($entity)] = $this->snapshot($entity);
        if ($entity instanceof Model) {
            $entity->clearLoadedRelations();
        }
        return $entity;
    }

    /** 载入关系（懒加载）。 */
    /** @deprecated 用 {@see loadRelationship()} 代替。 */
    public function load_relationship(mixed ...$args): mixed
    {
        return $this->loadRelationship(...$args);
    }

    public function loadRelationship(object $owner, RelationshipMetadata $relationship): mixed
    {
        $ownerMeta = $this->registry->metadataFor($owner::class);
        return match ($relationship->kind) {
            RelationshipMetadata::MANY_TO_ONE => $this->load_to_one($owner, $ownerMeta, $relationship),
            RelationshipMetadata::ONE_TO_MANY => $this->load_to_many($owner, $ownerMeta, $relationship),
            RelationshipMetadata::MANY_TO_MANY => $this->load_many_to_many($owner, $ownerMeta, $relationship),
            default => null,
        };
    }

    /** 多对一：按外键取目标对象。 */
    private function load_to_one(object $owner, EntityMetadata $ownerMeta, RelationshipMetadata $relationship): ?object
    {
        $foreignKey = $this->foreign_key_column($ownerMeta, $relationship);
        $columnMeta = $ownerMeta->findColumn($foreignKey);
        if ($columnMeta === null) {
            return null;
        }
        $value = $this->propertyValue($owner, $columnMeta->property);
        if ($value === null) {
            return null;
        }
        return $this->get($relationship->target, $value);
    }

    /** 一对多：按目标表外键 IN (本表主键) 取回并分组。 */
    private function load_to_many(object $owner, EntityMetadata $ownerMeta, RelationshipMetadata $relationship): array
    {
        $ownerPrimaryKey = $ownerMeta->getSinglePrimaryKey();
        if ($ownerPrimaryKey === null) {
            throw PbatisException::mappingError('复合主键暂不支持关系加载：' . $ownerMeta->entityClass);
        }
        $ownerId = $this->propertyValue($owner, $ownerPrimaryKey->property);
        if ($ownerId === null) {
            return [];
        }
        $targetMeta = $this->registry->metadataFor($relationship->target);
        $targetRelationship = $targetMeta->getRelationship($relationship->mappedBy ?? '');
        if ($targetRelationship === null) {
            throw PbatisException::mappingError(
                '目标实体 ' . $targetMeta->entityClass . ' 上没有关系 ' . $relationship->mappedBy);
        }
        $foreignKeyColumn = $this->foreign_key_column($targetMeta, $targetRelationship);
        $targetTable = $this->tableOf($targetMeta);
        $select = (new Select())->selectFrom($targetTable)
            ->where($targetTable->column($foreignKeyColumn)->eq($ownerId));
        $this->apply_order_by($select, $targetMeta, $relationship->orderBy);
        $result = $this->executeRead($select);
        $items = [];
        foreach ($result->all() as $row) {
            $items[] = $this->hydrate($targetMeta, $row);
        }
        return $items;
    }

    /** 多对多：经中间表取回目标集合。 */
    private function load_many_to_many(object $owner, EntityMetadata $ownerMeta, RelationshipMetadata $relationship): array
    {
        $ownerPrimaryKey = $ownerMeta->getSinglePrimaryKey();
        if ($ownerPrimaryKey === null) {
            throw PbatisException::mappingError('复合主键暂不支持关系加载：' . $ownerMeta->entityClass);
        }
        $ownerId = $this->propertyValue($owner, $ownerPrimaryKey->property);
        if ($ownerId === null) {
            return [];
        }
        $targetMeta = $this->registry->metadataFor($relationship->target);
        $targetTable = $this->tableOf($targetMeta);
        $targetPrimaryKey = $targetMeta->getSinglePrimaryKey();
        if ($targetPrimaryKey === null) {
            throw PbatisException::mappingError('复合主键暂不支持关系加载：' . $targetMeta->entityClass);
        }
        $joinTable = new Table($relationship->joinTable ?? '');
        $joinTable->appendColumn(new Column($relationship->joinColumns ?? '', new \Pbatis\Types\IntegerType()));
        $joinTable->appendColumn(new Column($relationship->inverseJoinColumns ?? '', new \Pbatis\Types\IntegerType()));

        $select = (new Select())
            ->selectFrom($targetTable)
            ->join($joinTable, $joinTable->column($relationship->inverseJoinColumns ?? '')
                ->eq($targetTable->column($targetPrimaryKey->column)))
            ->where($joinTable->column($relationship->joinColumns ?? '')->eq($ownerId));
        $result = $this->executeRead($select);
        $items = [];
        foreach ($result->all() as $row) {
            $items[] = $this->hydrate($targetMeta, $row);
        }
        return $items;
    }

    /** 关系的外键列名。 */
    private function foreign_key_column(EntityMetadata $metadata, RelationshipMetadata $relationship): string
    {
        if ($relationship->foreignKey !== null) {
            return $relationship->foreignKey;
        }
        $targetMeta = $this->registry->metadataFor($relationship->target);
        $shortName = (new \ReflectionClass($relationship->target))->getShortName();
        return $this->registry->snakeCase($shortName) . '_id';
    }

    /** 排序。 */
    private function apply_order_by(Select $select, EntityMetadata $metadata, ?string $orderBy): void
    {
        if ($orderBy === null || trim($orderBy) === '') {
            return;
        }
        $table = $this->tableOf($metadata);
        foreach (explode(',', $orderBy) as $part) {
            $pieces = preg_split('/\s+/', trim($part)) ?: [];
            $column = $pieces[0] ?? '';
            $descending = isset($pieces[1]) && strtolower($pieces[1]) === 'desc';
            $ref = $table->column($column);
            $select->orderBy($descending ? $ref->desc() : $ref->asc());
        }
    }

    // ---------- 内部 ----------

    /** 执行写入。 */
    private function do_insert(Connection $connection, object $entity): void
    {
        $metadata = $this->registry->metadataFor($entity::class);
        foreach ($this->interceptors as $interceptor) {
            $interceptor->before_insert($this, $entity);
        }
        $this->sync_foreign_keys($entity, $metadata);
        $this->prepare_insert_fields($entity, $metadata);

        if ($metadata->isJoined()) {
            $this->do_insert_joined($connection, $entity, $metadata);
        } else {
            $table = $this->tableOf($metadata);
            $values = $this->insert_values($entity, $metadata);
            if ($metadata->discriminatorValue !== null && $metadata->discriminatorColumn !== null) {
                // SINGLE_TABLE 子类：写入鉴别器值
                $values[$metadata->discriminatorColumn->column] = $metadata->discriminatorValue;
            }
            $result = $connection->execute((new Insert($table))->values($values));
            $this->backfill_primary_key($entity, $metadata, $result);
        }
        $objectId = spl_object_id($entity);
        $this->snapshots[$objectId] = $this->snapshot($entity);
        // 登记为已加载对象：后续修改会被脏检查捕获
        $this->updates[$objectId] = $entity;
        $key = $this->primaryKeyValue($metadata, $entity);
        if ($key !== null) {
            $this->identity_map_put($entity::class, $key, $entity);
        }
        $this->write_join_rows($connection, $entity, $metadata);
        foreach ($this->interceptors as $interceptor) {
            $interceptor->after_insert($this, $entity);
        }
    }

    /** 收集实体在当前表上的插入值。 */
    private function insert_values(object $entity, EntityMetadata $metadata, ?string $tableName = null): array
    {
        $values = [];
        foreach ($metadata->columns as $column) {
            if ($tableName !== null) {
                $target = $metadata->tableOfProperty($column->property);
                if ($target === null || $target !== $tableName) {
                    continue;
                }
            }
            if ($column->autoincrement) {
                $value = $this->propertyValue($entity, $column->property);
                if ($value === null) {
                    continue;
                }
            }
            $value = $this->propertyValue($entity, $column->property);
            if ($value === null) {
                $values[$column->column] = null;
                continue;
            }
            // 唯一索引列的零值写 NULL：否则多条记录的默认空值会互相冲突
            // （与 Hibernate / MyBatis-Plus 的既有行为一致）。
            if ($column->unique && !$column->primaryKey && $this->is_zero_value($value)) {
                $values[$column->column] = null;
                continue;
            }
            $values[$column->column] = $column->type->convert($value);
        }
        return $values;
    }

    /** 是否是「零值」（唯一索引列需要写 NULL 的场景）。 */
    private function is_zero_value(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value === false;
        }
        if (is_int($value) || is_float($value)) {
            return $value === 0;
        }
        if (is_string($value)) {
            return $value === '';
        }
        return false;
    }

    /** 回填自增主键。 */
    private function backfill_primary_key(object $entity, EntityMetadata $metadata, \Pbatis\Result $result): void
    {
        $primaryKey = $metadata->getSinglePrimaryKey();
        if ($primaryKey === null || !$primaryKey->autoincrement) {
            return;
        }
        if ($this->propertyValue($entity, $primaryKey->property) !== null) {
            return;
        }
        $generated = $result->lastInsertId();
        if ($generated !== null) {
            $this->setPropertyValue($entity, $primaryKey->property, $primaryKey->type->convert($generated));
        }
    }

    /**
     * JOINED 插入：先写根表（自增主键在此生成），再写各子表（复用主键）。
     */
    private function do_insert_joined(Connection $connection, object $entity, EntityMetadata $metadata): void
    {
        $physical = $metadata->physicalTables();
        $rootName = $metadata->rootTableName ?? $metadata->tableName;
        $ordered = $metadata->physicalTableNames();

        foreach ($ordered as $tableName) {
            $table = $physical[$tableName];
            $isRoot = $tableName === $rootName;
            $values = $this->insert_values($entity, $metadata, $tableName);

            if ($isRoot && $metadata->discriminatorColumn !== null) {
                if ($metadata->discriminatorValue !== null) {
                    $values[$metadata->discriminatorColumn->column] = $metadata->discriminatorValue;
                } elseif ($metadata->discriminatorColumn->default !== null) {
                    $values[$metadata->discriminatorColumn->column] = $metadata->discriminatorColumn->default;
                }
            }

            if (!$isRoot) {
                // 子表主键复用根表生成的值
                $primaryKey = $metadata->getSinglePrimaryKey();
                if ($primaryKey !== null) {
                    $id = $this->propertyValue($entity, $primaryKey->property);
                    if ($id !== null) {
                        $values[$primaryKey->column] = $primaryKey->type->convert($id);
                    }
                }
            }

            if ($values === []) {
                continue;
            }
            $result = $connection->execute((new Insert($table))->values($values));
            if ($isRoot) {
                $this->backfill_primary_key($entity, $metadata, $result);
            }
        }
    }

    /** 插入前填充版本号、租户与审计字段。 */
    private function prepare_insert_fields(object $entity, EntityMetadata $metadata): void
    {
        if ($metadata->tenantColumn !== null) {
            $tenant = TenantContext::get();
            if ($tenant !== null && $this->propertyValue($entity, $metadata->tenantColumn->property) === null) {
                $this->setPropertyValue($entity, $metadata->tenantColumn->property, $tenant);
            }
        }
        if ($metadata->versionColumn !== null) {
            $current = $this->propertyValue($entity, $metadata->versionColumn->property);
            if ($current === null) {
                $this->setPropertyValue($entity, $metadata->versionColumn->property, $metadata->versionInitial);
            }
        }
        $now = new \DateTimeImmutable();
        if ($metadata->createdAtColumn !== null) {
            $this->setPropertyValue(
                $entity,
                $metadata->createdAtColumn->property,
                $this->audit_value($entity, $metadata->createdAtColumn->property, $now)
            );
        }
        if ($metadata->updatedAtColumn !== null) {
            $this->setPropertyValue(
                $entity,
                $metadata->updatedAtColumn->property,
                $this->audit_value($entity, $metadata->updatedAtColumn->property, $now)
            );
        }
    }

    /** 审计字段的写入值：属性声明为 DateTimeInterface 时写对象，否则写格式化字符串。 */
    private function audit_value(object $entity, string $property, \DateTimeImmutable $now): mixed
    {
        // 点路径（嵌入字段）取叶子声明类的属性类型
        $type = strpos($property, '.') !== false
            ? $this->pathLeafReflection($entity, $property)?->getType()
            : PropertyAccessor::property($entity, $property)?->getType();
        if ($type instanceof \ReflectionNamedType
            && !$type->isBuiltin()
            && is_a($type->getName(), \DateTimeInterface::class, true)
        ) {
            return $now;
        }
        return $now->format('Y-m-d H:i:s');
    }

    /** 写多对多中间表。 */
    private function write_join_rows(Connection $connection, object $entity, EntityMetadata $metadata): void
    {
        $ownerPrimaryKey = $metadata->getSinglePrimaryKey();
        if ($ownerPrimaryKey === null) {
            return;
        }
        $ownerId = $this->propertyValue($entity, $ownerPrimaryKey->property);
        if ($ownerId === null) {
            return;
        }
        foreach ($metadata->relationships as $relationship) {
            if ($relationship->kind !== RelationshipMetadata::MANY_TO_MANY) {
                continue;
            }
            $value = $this->relationship_value($entity, $relationship);
            if (!is_array($value) && !$value instanceof \Traversable) {
                continue;
            }
            $targetMeta = $this->registry->metadataFor($relationship->target);
            $targetPrimaryKey = $targetMeta->getSinglePrimaryKey();
            if ($targetPrimaryKey === null) {
                continue;
            }
            $joinTable = new Table($relationship->joinTable ?? '');
            $joinTable->appendColumn(new Column(
                $relationship->joinColumns ?? '',
                new \Pbatis\Types\IntegerType()
            ));
            $joinTable->appendColumn(new Column(
                $relationship->inverseJoinColumns ?? '',
                new \Pbatis\Types\IntegerType()
            ));
            foreach ($value as $target) {
                if (!is_object($target)) {
                    continue;
                }
                $targetId = $this->propertyValue($target, $targetPrimaryKey->property);
                if ($targetId === null) {
                    continue;
                }
                $connection->execute((new Insert($joinTable))->values([
                    $relationship->joinColumns => $ownerId,
                    $relationship->inverseJoinColumns => $targetId,
                ]));
            }
        }
    }

    /** 执行更新（只写变化的列；JOINED 按物理表分组）。 */
    private function do_update(Connection $connection, object $entity): void
    {
        $metadata = $this->registry->metadataFor($entity::class);
        foreach ($this->interceptors as $interceptor) {
            $interceptor->before_update($this, $entity);
        }
        $objectId = spl_object_id($entity);
        $snapshot = $this->snapshots[$objectId] ?? [];

        // 收集变化的列：列元数据
        $changedColumns = [];
        foreach ($metadata->columns as $column) {
            if ($column->primaryKey || $this->isManagedColumn($metadata, $column)) {
                continue;
            }
            $old = $snapshot[$column->column] ?? null;
            $new = $this->propertyValue($entity, $column->property);
            if ($old !== $new) {
                $changedColumns[] = $column;
            }
        }
        // 没有任何实际变更时不更新：不能先无条件刷新 updated_at 再拿它当变更理由，
        // 否则只读事务提交也会写库、让乐观锁版本每次 GET 都 +1。
        if ($changedColumns === []) {
            return;
        }

        $updatedAt = null;
        if ($metadata->updatedAtColumn !== null) {
            $now = new \DateTimeImmutable();
            $value = $this->audit_value($entity, $metadata->updatedAtColumn->property, $now);
            $this->setPropertyValue($entity, $metadata->updatedAtColumn->property, $value);
            $updatedAt = [$metadata->updatedAtColumn, $value];
        }

        // 乐观锁：新版本号
        $versionColumn = $metadata->versionColumn;
        $newVersion = null;
        $oldVersion = null;
        if ($versionColumn !== null) {
            $oldVersion = $snapshot[$versionColumn->column] ?? null;
            if ($oldVersion === null) {
                throw PbatisException::mappingError(
                    '实体缺少版本快照，无法执行乐观锁更新：' . $metadata->entityClass);
            }
            $newVersion = ((int) $oldVersion) + 1;
        }

        if ($metadata->isJoined()) {
            $affected = $this->do_update_joined(
                $connection, $entity, $metadata, $changedColumns, $updatedAt,
                $versionColumn, $oldVersion, $newVersion
            );
        } else {
            $table = $this->tableOf($metadata);
            $update = new Update($table);
            foreach ($changedColumns as $column) {
                $new = $this->propertyValue($entity, $column->property);
                $update->set($column->column, $new === null ? null : $column->type->convert($new));
            }
            if ($updatedAt !== null) {
                $update->set($updatedAt[0]->column, $updatedAt[0]->type->convert($updatedAt[1]));
            }
            foreach ($this->primary_key_conditions($metadata, $table, $entity) as $condition) {
                $update->where($condition);
            }
            if ($versionColumn !== null) {
                $update->set($versionColumn->column, $newVersion);
                $update->where($table->column($versionColumn->column)->eq($oldVersion));
            }
            $affected = $versionColumn !== null
                ? $connection->execute($update)->rowCount()
                : (($changedColumns !== [] || $updatedAt !== null)
                    ? $connection->execute($update)->rowCount() : 1);
        }

        if ($versionColumn !== null) {
            if ($affected === 0) {
                throw OptimisticLockException::conflict(
                    $metadata->entityClass,
                    $this->primaryKeyValue($metadata, $entity)
                );
            }
            $this->setPropertyValue($entity, $versionColumn->property, $newVersion);
        }
        foreach ($this->interceptors as $interceptor) {
            $interceptor->after_update($this, $entity);
        }
    }

    /**
     * JOINED 更新：按列所属物理表分组，逐表发 UPDATE。乐观锁在根表校验。
     */
    private function do_update_joined(
        Connection $connection,
        object $entity,
        EntityMetadata $metadata,
        array $changedColumns,
        ?array $updatedAt,
        ?ColumnMetadata $versionColumn,
        mixed $oldVersion,
        mixed $newVersion,
    ): int {
        $physical = $metadata->physicalTables();
        $rootName = $metadata->rootTableName ?? $metadata->tableName;
        $groups = [];
        foreach ($changedColumns as $column) {
            $groups[$metadata->tableOfProperty($column->property) ?? $rootName][] = [$column, null];
        }
        if ($updatedAt !== null) {
            $groups[$metadata->tableOfProperty($updatedAt[0]->property) ?? $rootName][] = $updatedAt;
        }
        if ($versionColumn !== null) {
            $groups[$metadata->tableOfProperty($versionColumn->property) ?? $rootName][] =
                [$versionColumn, $newVersion, $oldVersion];
        }

        $affected = 1;
        foreach ($groups as $tableName => $items) {
            $table = $physical[$tableName] ?? null;
            if ($table === null) {
                continue;
            }
            $update = new Update($table);
            foreach ($items as $item) {
                /** @var ColumnMetadata $column */
                $column = $item[0];
                $value = $item[1] ?? $this->propertyValue($entity, $column->property);
                $update->set($column->column, $value === null ? null : $column->type->convert($value));
                if (isset($item[2])) {
                    $update->where($table->column($column->column)->eq($item[2]));
                }
            }
            $primaryKey = $metadata->getSinglePrimaryKey();
            if ($primaryKey !== null) {
                $id = $this->propertyValue($entity, $primaryKey->property);
                if ($id !== null) {
                    $update->where($table->column($primaryKey->column)->eq($id));
                }
            }
            $rows = $connection->execute($update)->rowCount();
            if ($versionColumn !== null && $tableName === $rootName) {
                $affected = $rows;
            }
        }
        return $affected;
    }

    /** 主键条件（支持复合主键）。 */
    private function primary_key_conditions(
        EntityMetadata $metadata,
        Table $table,
        object $entity,
    ): array {
        $conditions = [];
        foreach ($metadata->getPrimaryKeyColumns() as $column) {
            $value = $this->propertyValue($entity, $column->property);
            if ($value === null) {
                throw PbatisException::mappingError(
                    '实体没有主键值，拒绝执行写操作：' . $metadata->entityClass);
            }
            $conditions[] = $table->column($column->column)->eq($value);
        }
        if ($metadata->tenantColumn !== null && TenantContext::get() !== null) {
            $tenantColumn = $metadata->tenantColumn;
            $conditions[] = $table->column($tenantColumn->column)
                ->eq($tenantColumn->type->convert(TenantContext::get()));
        }
        if ($conditions === []) {
            throw PbatisException::mappingError('实体没有主键：' . $metadata->entityClass);
        }
        return $conditions;
    }

    /** 执行删除（启用逻辑删除时改为置位标记列）。 */
    private function do_delete(Connection $connection, object $entity): void
    {
        $metadata = $this->registry->metadataFor($entity::class);
        foreach ($this->interceptors as $interceptor) {
            $interceptor->before_delete($this, $entity);
        }
        $table = $this->tableOf($metadata);
        $primaryKey = $metadata->getSinglePrimaryKey();
        $id = $primaryKey !== null ? $this->propertyValue($entity, $primaryKey->property) : null;

        if ($metadata->softDeleteColumn !== null) {
            // 逻辑删除只置位标记列所在表
            $flagTable = $metadata->isJoined()
                ? ($metadata->tableOfProperty($metadata->softDeleteColumn->property)
                    ?? ($metadata->rootTableName ?? $metadata->tableName))
                : $metadata->tableName;
            $target = $metadata->isJoined()
                ? ($metadata->physicalTables()[$flagTable] ?? $table)
                : $table;
            $update = new Update($target);
            $update->set(
                $metadata->softDeleteColumn->column,
                $metadata->softDeleteColumn->type->convert($metadata->softDeleteValue)
            );
            foreach ($this->primary_key_conditions($metadata, $target, $entity) as $condition) {
                $update->where($condition);
            }
            $connection->execute($update);
            $this->setPropertyValue(
                $entity,
                $metadata->softDeleteColumn->property,
                $metadata->softDeleteColumn->type->fetch($metadata->softDeleteValue)
            );
        } elseif ($metadata->isJoined()) {
            // JOINED 物理删除：先删子表，最后删根表（满足外键约束）
            $physical = $metadata->physicalTables();
            $rootName = $metadata->rootTableName ?? $metadata->tableName;
            foreach (array_reverse($metadata->physicalTableNames()) as $tableName) {
                $target = $physical[$tableName] ?? null;
                if ($target === null || $id === null) {
                    continue;
                }
                $delete = new Delete($target);
                if ($primaryKey !== null) {
                    $delete->where($target->column($primaryKey->column)->eq($id));
                }
                $connection->execute($delete);
            }
        } else {
            $delete = new Delete($table);
            foreach ($this->primary_key_conditions($metadata, $table, $entity) as $condition) {
                $delete->where($condition);
            }
            $connection->execute($delete);
        }
        $key = $this->identity_key($this->primaryKeyValue($metadata, $entity));
        unset($this->identityMap[$entity::class][$key]);
        foreach ($this->interceptors as $interceptor) {
            $interceptor->after_delete($this, $entity);
        }
    }

    /**
     * 恢复逻辑删除的实体。
     *
     * <p>把逻辑删除标记列置回存活取值。</p>
     */
    public function restore(object $entity): object
    {
        $metadata = $this->registry->metadataFor($entity::class);
        if ($metadata->softDeleteColumn === null) {
            throw PbatisException::mappingError(
                '实体没有启用逻辑删除：' . $metadata->entityClass);
        }
        $table = $this->tableOf($metadata);
        $update = new Update($table);
        $update->set(
            $metadata->softDeleteColumn->column,
            $metadata->softDeleteColumn->type->convert($metadata->activeValue)
        );
        foreach ($this->primary_key_conditions($metadata, $table, $entity) as $condition) {
            $update->where($condition);
        }
        $this->connection()->execute($update);
        $this->setPropertyValue(
            $entity,
            $metadata->softDeleteColumn->property,
            $metadata->softDeleteColumn->type->fetch($metadata->activeValue)
        );
        $objectId = spl_object_id($entity);
        $this->snapshots[$objectId] = $this->snapshot($entity);
        return $entity;
    }

    /** 逻辑删除过滤条件（实体未启用逻辑删除时返回 null）。 */
    /** @deprecated 用 {@see softDeleteCondition()} 代替。 */
    public function soft_delete_condition(mixed ...$args): ?SqlElement
    {
        return $this->softDeleteCondition(...$args);
    }

    public function softDeleteCondition(EntityMetadata $metadata, Table $table): ?SqlElement
    {
        $column = $metadata->softDeleteColumn;
        if ($column === null) {
            return null;
        }
        return $table->column($column->column)->eq($column->type->convert($metadata->activeValue));
    }

    /**
     * 租户过滤条件。实体启用租户隔离但未设置租户上下文时抛错，避免跨租户泄漏。
     */
    /** @deprecated 用 {@see tenantCondition()} 代替。 */
    public function tenant_condition(mixed ...$args): ?SqlElement
    {
        return $this->tenantCondition(...$args);
    }

    public function tenantCondition(EntityMetadata $metadata, Table $table): ?SqlElement
    {
        $column = $metadata->tenantColumn;
        if ($column === null) {
            return null;
        }
        $tenant = TenantContext::get();
        if ($tenant === null) {
            throw PbatisException::mappingError(
                '访问租户实体 ' . $metadata->entityClass . ' 前必须设置 TenantContext');
        }
        return $table->column($column->column)->eq($column->type->convert($tenant));
    }

    /** 同步外键：多对一关系的目标主键写入本表外键列。 */
    private function sync_foreign_keys(object $entity, EntityMetadata $metadata): void
    {
        foreach ($metadata->relationships as $relationship) {
            if ($relationship->kind !== RelationshipMetadata::MANY_TO_ONE) {
                continue;
            }
            $value = $this->relationship_value($entity, $relationship);
            if (!is_object($value)) {
                continue;
            }
            $foreignKeyColumn = $this->foreign_key_column($metadata, $relationship);
            $columnMeta = $metadata->findColumn($foreignKeyColumn);
            if ($columnMeta === null) {
                continue;
            }
            if ($this->propertyValue($entity, $columnMeta->property) !== null) {
                continue;
            }
            $targetMeta = $this->registry->metadataFor($value::class);
            $targetPrimaryKey = $targetMeta->getSinglePrimaryKey();
            if ($targetPrimaryKey === null) {
                continue;
            }
            $targetId = $this->propertyValue($value, $targetPrimaryKey->property);
            if ($targetId !== null) {
                $this->setPropertyValue($entity, $columnMeta->property, $targetId);
            }
        }
    }

    /** 实体 → 逻辑 Table（JOINED 下使用根表名，列访问器路由到各物理表）。 */
    /** @deprecated 用 {@see tableOf()} 代替。 */
    public function table_of(mixed ...$args): Table
    {
        return $this->tableOf(...$args);
    }

    public function tableOf(EntityMetadata $metadata): Table
    {
        $physical = $metadata->physicalTables();
        $rootName = $metadata->isJoined() ? ($metadata->rootTableName ?? $metadata->tableName) : $metadata->tableName;
        $main = $physical[$rootName] ?? reset($physical);
        if ($main === false) {
            $main = new Table($rootName);
        }

        // 主表补齐全部列（供 findColumn / getType 解析）
        foreach ($metadata->columns as $column) {
            if ($main->findColumn($column->column) === null) {
                $main->appendColumn(new \Pbatis\Schema\Column(
                    $column->column,
                    $column->type,
                    $column->primaryKey,
                    $column->nullable,
                    false,
                    $column->unique,
                    $column->default,
                ));
            }
        }
        if ($metadata->discriminatorColumn !== null
            && $main->findColumn($metadata->discriminatorColumn->column) === null) {
            $main->appendColumn(new \Pbatis\Schema\Column(
                $metadata->discriminatorColumn->column,
                $metadata->discriminatorColumn->type,
                false,
                false,
            ));
        }

        // 列引用路由：每列指向其物理表
        $byColumn = [];
        foreach ($metadata->columns as $column) {
            $tableName = $metadata->tableOfProperty($column->property) ?? $rootName;
            $byColumn[$column->column] = $physical[$tableName] ?? $main;
        }
        if ($metadata->discriminatorColumn !== null) {
            $byColumn[$metadata->discriminatorColumn->column] = $physical[$rootName] ?? $main;
        }
        $main->c = new EntityColumnCollection($main, $byColumn);
        return $main;
    }

    /** 行 → 实体（支持继承多态：按鉴别器值解析为具体子类）。 */
    public function hydrate(EntityMetadata $metadata, array $row): object
    {
        // 继承根实体：按鉴别器值定位子类
        if ($metadata->isInheritanceRoot() && $metadata->discriminatorColumn !== null) {
            $discColumn = $metadata->discriminatorColumn->column;
            if (isset($row[$discColumn])) {
                $subClass = $this->registry->discriminatorClass(
                    $metadata->entityClass,
                    (string) $row[$discColumn]
                );
                if ($subClass !== null && $subClass !== $metadata->entityClass) {
                    $subMeta = $this->registry->metadataFor($subClass);
                    if ($subMeta->isJoined()) {
                        // JOINED：补查子类特有列
                        $primaryKey = $metadata->getSinglePrimaryKey();
                        if ($primaryKey !== null && isset($row[$primaryKey->column])) {
                            $id = $row[$primaryKey->column];
                            $subTable = $this->tableOf($subMeta);
                            $fullRow = $this->executeRead(
                                $this->entitySelect($subMeta)
                                    ->where($subTable->column($primaryKey->column)->eq($id))
                            )->first();
                            if ($fullRow !== null) {
                                $row = $fullRow;
                                $metadata = $subMeta;
                            }
                        }
                    } else {
                        // SINGLE_TABLE：所有列在同一行，直接用子类元数据
                        $metadata = $subMeta;
                    }
                }
            }
        }
        return $this->hydrate_concrete($metadata, $row);
    }

    /** 行 → 实体（具体类型，无多态解析）。 */
    private function hydrate_concrete(EntityMetadata $metadata, array $row): object
    {
        $reflection = new \ReflectionClass($metadata->entityClass);
        $entity = $reflection->newInstanceWithoutConstructor();
        if ($entity instanceof Model) {
            $entity->bindSession($this);
        }
        foreach ($metadata->columns as $column) {
            if (!array_key_exists($column->column, $row)) {
                continue;
            }
            $this->setPropertyValue(
                $entity,
                $column->property,
                $this->assign_value($entity, $column, $row[$column->column])
            );
        }
        // 关系属性置为未初始化，访问时触发懒加载
        foreach ($metadata->relationships as $relationship) {
            unset($entity->{$relationship->property});
        }
        // 记录原值快照并纳入脏检查：加载后的实体改属性后 commit() 即可落库
        $objectId = spl_object_id($entity);
        $this->snapshots[$objectId] = $this->snapshot($entity);
        $this->updates[$objectId] = $entity;
        $key = $this->primaryKeyValue($metadata, $entity);
        if ($key !== null) {
            $this->identity_map_put($metadata->entityClass, $key, $entity);
        }
        return $entity;
    }

    /** 取值并适配属性类型（DateTimeInterface 属性自动转对象）。 */
    private function assign_value(object $entity, ColumnMetadata $column, mixed $raw): mixed
    {
        $value = $column->type->fetch($raw);
        if ($value === null || !is_string($value)) {
            return $value;
        }
        $type = strpos($column->property, '.') !== false
            ? $this->pathLeafReflection($entity, $column->property)?->getType()
            : PropertyAccessor::property($entity, $column->property)?->getType();
        if ($type instanceof \ReflectionNamedType
            && !$type->isBuiltin()
            && is_a($type->getName(), \DateTimeInterface::class, true)
        ) {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception) {
                return $value;
            }
        }
        return $value;
    }

    /** 属性当前值。 */
    /** @deprecated 用 {@see propertyValue()} 代替。 */
    public function property_value(mixed ...$args): mixed
    {
        return $this->propertyValue(...$args);
    }

    public function propertyValue(object $entity, string $property): mixed
    {
        if (strpos($property, '.') !== false) {
            return PropertyAccessor::getPath($entity, $property);
        }
        $reflection = PropertyAccessor::property($entity, $property);
        if ($reflection === null || !$reflection->isInitialized($entity)) {
            return null;
        }
        return $reflection->getValue($entity);
    }

    /** 写属性（字符串值写入 DateTimeInterface 属性时自动转对象）。 */
    /** @deprecated 用 {@see setPropertyValue()} 代替。 */
    public function set_property_value(mixed ...$args): void
    {
        $this->setPropertyValue(...$args);
    }

    public function setPropertyValue(object $entity, string $property, mixed $value): void
    {
        $isPath = strpos($property, '.') !== false;
        if ($isPath) {
            // 叶子段的类型用于 DateTime 转换；嵌入链中间对象未初始化时按声明类型反射
            $reflection = $this->pathLeafReflection($entity, $property);
        } else {
            $reflection = PropertyAccessor::property($entity, $property);
        }
        if ($reflection === null) {
            throw new \ReflectionException(sprintf('Property %s::$%s does not exist', $entity::class, $property));
        }
        if ($value !== null && is_string($value)) {
            $type = $reflection->getType();
            if ($type instanceof \ReflectionNamedType
                && !$type->isBuiltin()
                && is_a($type->getName(), \DateTimeInterface::class, true)
            ) {
                try {
                    $value = new \DateTimeImmutable($value);
                } catch (\Exception) {
                    // 保留原字符串，交由类型系统报错
                }
            }
        }
        if ($isPath) {
            PropertyAccessor::setPath($entity, $property, $value);
        } else {
            $reflection->setValue($entity, $value);
        }
    }

    /**
     * 定位点路径末段的 ReflectionProperty（嵌入链中间对象未初始化时按声明类型反射）。
     */
    private function pathLeafReflection(object $entity, string $path): ?\ReflectionProperty
    {
        $segments = explode('.', $path);
        $leaf = array_pop($segments);
        $cursor = $entity;
        foreach ($segments as $segment) {
            $ref = PropertyAccessor::property($cursor, $segment);
            if ($ref === null) {
                return null;
            }
            $next = $ref->isInitialized($cursor) ? $ref->getValue($cursor) : null;
            if (is_object($next)) {
                $cursor = $next;
                continue;
            }
            // 未初始化：用声明类型类作为游标继续向下找
            $type = $ref->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || !class_exists($type->getName())) {
                return null;
            }
            $cursor = new \ReflectionClass($type->getName());
        }
        if ($cursor instanceof \ReflectionClass) {
            return $cursor->hasProperty($leaf) ? $cursor->getProperty($leaf) : null;
        }
        return PropertyAccessor::property($cursor, $leaf);
    }

    /** 原值快照。 */
    private function snapshot(object $entity): array
    {
        $metadata = $this->registry->metadataFor($entity::class);
        $snapshot = [];
        foreach ($metadata->columns as $column) {
            $snapshot[$column->column] = $this->propertyValue($entity, $column->property);
        }
        return $snapshot;
    }

    /** 实体主键值。 */
    /** @deprecated 用 {@see primaryKeyValue()} 代替。 */
    public function primary_key_value(mixed ...$args): mixed
    {
        return $this->primaryKeyValue(...$args);
    }

    public function primaryKeyValue(EntityMetadata $metadata, object $entity): mixed
    {
        if ($metadata->isCompositeKey()) {
            $parts = [];
            foreach ($metadata->primaryKeys as $property) {
                $value = $this->propertyValue($entity, $property);
                if ($value === null) {
                    return null;
                }
                $parts[] = $value;
            }
            return implode('#', $parts);
        }
        return $this->propertyValue($entity, $metadata->primaryKeys[0]);
    }

    private function identity_key(mixed $id): string
    {
        return is_scalar($id) ? (string) $id : md5(serialize($id));
    }

    private function identity_map_get(string $entityClass, mixed $id): ?object
    {
        foreach ($this->identityCacheKeys($entityClass, $id) as $key) {
            $cached = $this->identityMap[$entityClass][$key] ?? null;
            if ($cached !== null) {
                return $cached;
            }
        }
        return null;
    }

    private function identity_map_put(string $entityClass, mixed $id, object $entity): void
    {
        $this->identityMap[$entityClass][$this->identityCacheKey($entityClass, $id, $entity)] = $entity;
    }

    /**
     * 读一级缓存时的候选键。
     *
     * <p>默认只有一把键；分片会话跨分片查找时返回各分片的键。</p>
     *
     * @return string[]
     */
    protected function identityCacheKeys(string $entityClass, mixed $id): array
    {
        return [$this->identity_key($id)];
    }

    /**
     * 写一级缓存时的键。
     *
     * <p>分片会话按实体所属分片生成不同的键，避免跨分片主键相同时互相覆盖。</p>
     */
    protected function identityCacheKey(string $entityClass, mixed $id, object $entity): string
    {
        return $this->identity_key($id);
    }

    /** 会话连接（懒创建）。 */
    public function connection(): Connection
    {
        if ($this->closed) {
            throw PbatisException::invalidTransactionState('会话已关闭');
        }
        if ($this->connection === null) {
            $this->connection = $this->engine->connect();
        }
        return $this->connection;
    }

    /**
     * 只读连接：事务外且配置了从库时走从库，否则回落主库。
     *
     * <p>事务内一律使用主库连接（事务只能落在主库上）。</p>
     */
    /** @deprecated 用 {@see readConnection()} 代替。 */
    public function read_connection(mixed ...$args): Connection
    {
        return $this->readConnection(...$args);
    }

    public function readConnection(): Connection
    {
        if ($this->closed) {
            throw PbatisException::invalidTransactionState('会话已关闭');
        }
        if ($this->inTransaction) {
            return $this->connection();
        }
        if ($this->readConnection === null) {
            $replica = $this->engine->connectReplica();
            if ($replica === null) {
                // 无从库 / 保护窗口内 / 从库不可用 → 走主库
                return $this->connection();
            }
            $this->readConnection = $replica;
        }
        return $this->readConnection;
    }

    /**
     * 调用存储过程（走主库连接，可参与当前事务）。
     *
     * <pre>{@code
     * $session->callProcedure('add_order', [1, '张三']);
     * }</pre>
     *
     * @param string $name 过程名
     * @param array<int, mixed|\Pbatis\Sql\ProcedureParam> $params IN 参数
     */
    public function callProcedure(string $name, array $params = []): \Pbatis\Result
    {
        return $this->execute(new ProcedureCall($name, $params, ProcedureCall::PROCEDURE));
    }

    /** 调用标量函数并返回值（走主库连接）。 */
    public function callFunction(string $name, array $params = []): mixed
    {
        return $this->execute(new ProcedureCall($name, params: $params, mode: ProcedureCall::FUNCTION))->scalar();
    }

    /** 调用表函数并返回结果集（走主库连接）。 */
    public function callTableFunction(string $name, array $params = []): \Pbatis\Result
    {
        return $this->execute(new ProcedureCall($name, $params, ProcedureCall::TABLE_FUNCTION));
    }

    /** 执行只读语句（走从库路由）。 */
    /** @deprecated 用 {@see executeRead()} 代替。 */
    public function execute_read(mixed ...$args): \Pbatis\Result
    {
        return $this->executeRead(...$args);
    }

    public function executeRead(SqlElement $statement): \Pbatis\Result
    {
        return $this->readConnection()->execute($statement);
    }

    /** 关闭会话。 */
    public function close(): void
    {
        if ($this->inTransaction && $this->connection !== null) {
            $this->connection->rollback();
        }
        $this->inTransaction = false;
        $this->closed = true;
        $this->connection?->close();
        $this->connection = null;
        $this->readConnection?->close();
        $this->readConnection = null;
    }
}
