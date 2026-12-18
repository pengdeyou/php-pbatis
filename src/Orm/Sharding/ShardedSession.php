<?php

declare(strict_types=1);

namespace Pbatis\Orm\Sharding;

use Pbatis\Connection;
use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Session;
use Pbatis\Result;
use Pbatis\Sql\BinaryExpression;
use Pbatis\Sql\BindParameter;
use Pbatis\Sql\ClauseList;
use Pbatis\Sql\ColumnRef;
use Pbatis\Sql\Delete;
use Pbatis\Sql\FunctionCall;
use Pbatis\Sql\Insert;
use Pbatis\Sql\Literal;
use Pbatis\Sql\Select;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\Update;

/**
 * 水平分片会话：把数据按分片键分散到多个独立数据库。
 *
 * <p>对应 PyBatis 的 {@code ext.horizontal_shard}（{@code ShardedSession}）：
 * 一个 shard 就是一个独立的 {@see Engine}（独立数据库）。</p>
 *
 * <p>路由规则：</p>
 * <ul>
 *   <li><b>写入</b>：按实体的分片键值路由到对应分片；实体记住自己的分片，
 *       后续更新 / 删除走同一分片。</li>
 *   <li><b>按主键读</b>：查询条件里没有分片键时，遍历所有分片，命中即返回。</li>
 *   <li><b>列表读</b>：条件里有分片键 → 只查该分片；没有 → 查全部分片并合并结果。</li>
 *   <li><b>条件更新 / 删除</b>：条件里有分片键 → 只作用于该分片；没有 → 作用于全部分片。</li>
 * </ul>
 *
 * <pre>{@code
 * $session = new ShardedSession(
 *     engine: $metaEngine,
 *     registry: $registry,
 *     shards: ['s0' => $engine0, 's1' => $engine1],
 *     shardColumn: 'user_id',
 * );
 * $session->add($order);
 * $session->commit();          // 按 user_id 落到对应分片
 * $rows = $session->query(Order::class)->all();   // 跨分片合并
 * }</pre>
 *
 * <p><b>限制</b>：</p>
 * <ul>
 *   <li>事务只在单个分片内有效（跨分片事务不支持）。</li>
 *   <li>跨分片合并的结果<b>不保证全局顺序</b>（各分片各自排序）。</li>
 *   <li>分片间主键应全局唯一（推荐雪花 ID），否则一级缓存需要按分片隔离。</li>
 * </ul>
 */
final class ShardedSession extends Session
{
    /** @var array<string, Engine> 分片 → 引擎 */
    private array $shards = [];

    /** @var array<string, Connection> 分片 → 连接 */
    private array $shardConnections = [];

    /** @var array<int, string> 实体对象 ID → 分片 ID */
    private array $entityShards = [];

    /** 固定分片（非空时所有读写都走该分片）。 */
    private ?string $pinnedShard = null;

    /** @var callable(mixed, string[]): string 分片键值 → 分片 ID */
    private $shardResolver;

    /**
     * @param Engine $engine 主引擎（元数据 / 不分片时的兜底）
     * @param MetadataRegistry $registry 实体元数据
     * @param array<string, Engine> $shards 分片 → 引擎
     * @param string $shardColumn 分片键列名（数据库列名）
     * @param callable|null $shardResolver 分片键值 → 分片 ID；默认按哈希取模
     * @param \Pbatis\Orm\Interceptor\SessionInterceptor[] $interceptors 会话拦截器
     */
    public function __construct(
        Engine $engine,
        MetadataRegistry $registry,
        array $shards,
        private string $shardColumn,
        ?callable $shardResolver = null,
        array $interceptors = [],
    ) {
        parent::__construct($engine, $registry, $interceptors);
        foreach ($shards as $shardId => $shardEngine) {
            $this->bindShard((string) $shardId, $shardEngine);
        }
        if ($this->shards === []) {
            throw PbatisException::argumentError('至少需要配置一个分片');
        }
        $this->shardResolver = $shardResolver ?? self::default_resolver();
    }

    /** 默认分片解析：按分片键值的哈希取模。 */
    public static function default_resolver(): callable
    {
        return static function (mixed $value, array $shardIds): string {
            $count = count($shardIds);
            if ($count === 1) {
                return $shardIds[0];
            }
            $hash = is_int($value) ? $value : crc32((string) $value);
            return $shardIds[abs($hash) % $count];
        };
    }

    /** 绑定分片。 */
    public function bindShard(string $shardId, Engine $engine): self
    {
        $this->shards[$shardId] = $engine;
        return $this;
    }

    /** @return array<string, Engine> */
    public function getShards(): array
    {
        return $this->shards;
    }

    /** 分片键列名。 */
    public function getShardColumn(): string
    {
        return $this->shardColumn;
    }

    /**
     * 固定到某个分片：之后的读写全部走该分片。
     *
     * <p>适合「按分片做 mapping 级批量」这类没有实体信息的操作。</p>
     */
    public function forShard(string $shardId): self
    {
        if (!isset($this->shards[$shardId])) {
            throw PbatisException::argumentError('未知分片：' . $shardId);
        }
        $clone = clone $this;
        $clone->pinnedShard = $shardId;
        $clone->shardConnections = [];
        $clone->resetConnectionState();
        return $clone;
    }

    // ---------- 路由 ----------

    /** 实体所属分片（首次计算后记住，保证更新 / 删除落在同一分片）。 */
    public function shardForEntity(object $entity): string
    {
        $objectId = spl_object_id($entity);
        if (isset($this->entityShards[$objectId])) {
            return $this->entityShards[$objectId];
        }
        $metadata = $this->getRegistry()->metadataFor($entity::class);
        $column = $metadata->findColumn($this->shardColumn);
        if ($column === null) {
            throw PbatisException::mappingError(
                '实体 ' . $entity::class . ' 没有分片键列 ' . $this->shardColumn);
        }
        $value = $this->propertyValue($entity, $column->property);
        if ($value === null) {
            throw PbatisException::mappingError(
                '实体缺少分片键值（列 ' . $this->shardColumn . '）：' . $entity::class);
        }
        $shardId = ($this->shardResolver)($value, array_keys($this->shards));
        if (!isset($this->shards[$shardId])) {
            throw PbatisException::argumentError('分片解析结果不存在：' . $shardId);
        }
        $this->entityShards[$objectId] = $shardId;
        return $shardId;
    }

    /** 按实体选择写入连接。 */
    /** @deprecated 用 {@see connectionFor()} 代替。 */
    public function connection_for(mixed ...$args): Connection
    {
        return $this->connectionFor(...$args);
    }

    public function connectionFor(?object $entity = null): Connection
    {
        if ($entity === null) {
            return $this->connection();
        }
        return $this->shard_connection($this->shardForEntity($entity));
    }

    /** 批量写入分组键：同组实体必须落在同一分片。 */
    /** @deprecated 用 {@see bulkGroupKey()} 代替。 */
    public function bulk_group_key(mixed ...$args): string
    {
        return $this->bulkGroupKey(...$args);
    }

    public function bulkGroupKey(object $entity): string
    {
        return $this->shardForEntity($entity);
    }

    /**
     * 批量操作使用的连接。
     *
     * <p>带实体时按实体所在分片；mapping 级批量（没有实体）必须先固定分片，
     * 否则拒绝执行——避免数据写到默认库。</p>
     */
    /** @deprecated 用 {@see bulkConnectionFor()} 代替。 */
    public function bulk_connection_for(mixed ...$args): Connection
    {
        return $this->bulkConnectionFor(...$args);
    }

    public function bulkConnectionFor(?object $entity = null): Connection
    {
        if ($entity !== null) {
            return $this->shard_connection($this->shardForEntity($entity));
        }
        if ($this->pinnedShard !== null) {
            return $this->shard_connection($this->pinnedShard);
        }
        throw PbatisException::argumentError(
            '分片会话下的 mapping 级批量操作必须先指定分片：forShard(\'s0\')');
    }

    /** 读语句：分片路由 + 结果合并。 */
    /** @deprecated 用 {@see executeRead()} 代替。 */
    public function execute_read(mixed ...$args): Result
    {
        return $this->executeRead(...$args);
    }

    public function executeRead(SqlElement $statement): Result
    {
        if (!$statement instanceof Select) {
            return parent::executeRead($statement);
        }
        $shardIds = $this->shards_for_select($statement);
        if (count($shardIds) === 1 && $this->pinnedShard === $shardIds[0]) {
            return parent::executeRead($statement);
        }
        // 聚合计数：跨分片求和（各分片返回一行计数，合并后取首行会丢数据）
        if ($this->is_count_select($statement)) {
            $total = 0;
            $columnNames = [];
            foreach ($shardIds as $shardId) {
                $result = $this->shard_connection($shardId)->execute($statement);
                if ($columnNames === []) {
                    $columnNames = $result->getColumnNames();
                }
                $value = $result->scalar();
                $total += $value === null ? 0 : (int) $value;
            }
            return new Result($columnNames, [[$total]], $total);
        }

        // 分页必须在**合并后**统一做：分片内各自 LIMIT 会切错数据
        $limit = $statement->limit;
        $offset = $statement->offset ?? 0;
        $exec = $statement;
        if ($limit !== null || $statement->offset !== null) {
            $exec = clone $statement;
            $exec->limit = null;
            $exec->offset = null;
        }

        $rows = [];
        $columnNames = [];
        foreach ($shardIds as $shardId) {
            $result = $this->shard_connection($shardId)->execute($exec);
            if ($columnNames === []) {
                $columnNames = $result->getColumnNames();
            }
            foreach ($result->all() as $row) {
                $rows[] = $row;
            }
        }
        $rows = $this->sort_merged_rows($rows, $statement);
        if ($limit !== null) {
            $rows = array_slice($rows, max(0, $offset), $limit);
        }
        return new Result($columnNames, $rows, count($rows));
    }

    /**
     * 跨分片合并后做**全局排序**。
     *
     * <p>分片内各自 ORDER BY 不构成全局有序，合并后必须再排一次。
     * 目前支持单列排序（列引用）；表达式排序保持分片内顺序。</p>
     */
    private function sort_merged_rows(array $rows, Select $select): array
    {
        if ($rows === [] || $select->orderBy === []) {
            return $rows;
        }
        $element = $select->orderBy[0];
        $expression = $element->expression;
        if (!$expression instanceof ColumnRef) {
            return $rows;
        }
        $column = $expression->getName();
        $ascending = $element->ascending;
        usort($rows, static function (array $a, array $b) use ($column, $ascending): int {
            $cmp = self::compare_values($a[$column] ?? null, $b[$column] ?? null);
            return $ascending ? $cmp : -$cmp;
        });
        return $rows;
    }

    /** 比较两个值：数值按大小，其余按字符串字典序。 */
    private static function compare_values(mixed $a, mixed $b): int
    {
        if ($a === null && $b === null) {
            return 0;
        }
        if ($a === null) {
            return -1;
        }
        if ($b === null) {
            return 1;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return $a <=> $b;
        }
        return strcmp((string) $a, (string) $b);
    }

    /** 是否是 COUNT 聚合查询（跨分片需要求和而不是拼接行）。 */
    private function is_count_select(Select $select): bool
    {
        if (count($select->columns) !== 1) {
            return false;
        }
        $column = $select->columns[0];
        return $column instanceof FunctionCall && strtoupper($column->name) === 'COUNT';
    }

    /** 写语句：按分片键路由；没有分片键条件时作用于全部分片。 */
    public function execute(SqlElement $statement): Result
    {
        if (!$this->isWriteStatement($statement)) {
            return parent::execute($statement);
        }
        $affected = 0;
        $shardIds = $this->shards_for_statement($statement);
        if (count($shardIds) > 1) {
            // 广播到全部分片是**有意的全表操作**，放行编译器的 DML 护栏
            $statement = $this->allow_full_table($statement);
        }
        foreach ($shardIds as $shardId) {
            $affected += $this->shard_connection($shardId)->execute($statement)->rowCount();
        }
        return new Result([], [], $affected);
    }

    /**
     * 标记语句允许「无 WHERE 的全表操作」（分片广播专用）。
     *
     * <p>复制一份再标记，避免污染调用方持有的语句对象。</p>
     */
    private function allow_full_table(SqlElement $statement): SqlElement
    {
        if ($statement instanceof Update) {
            $copy = clone $statement;
            $copy->allowFullTable = true;
            return $copy;
        }
        if ($statement instanceof Delete) {
            $copy = clone $statement;
            $copy->allowFullTable = true;
            return $copy;
        }
        return $statement;
    }

    /** 关闭会话时一并关闭分片连接。 */
    public function close(): void
    {
        parent::close();
        foreach ($this->shardConnections as $connection) {
            $connection->close();
        }
        $this->shardConnections = [];
    }

    // ---------- 内部 ----------

    /** 是否为写语句。 */
    private function isWriteStatement(SqlElement $statement): bool
    {
        return $statement instanceof Insert
            || $statement instanceof Update
            || $statement instanceof Delete;
    }

    /** 分片连接（会话内复用）。 */
    private function shard_connection(string $shardId): Connection
    {
        if (!isset($this->shards[$shardId])) {
            throw PbatisException::argumentError('未知分片：' . $shardId);
        }
        if (!isset($this->shardConnections[$shardId])) {
            $this->shardConnections[$shardId] = $this->shards[$shardId]->connect();
        }
        return $this->shardConnections[$shardId];
    }

    /** 查询涉及的分片：有分片键条件 → 单分片；否则全部分片。 */
    private function shards_for_select(Select $select): array
    {
        if ($this->pinnedShard !== null) {
            return [$this->pinnedShard];
        }
        $value = $this->shard_value_from_select($select);
        if ($value !== null) {
            return [$this->resolve_shard($value)];
        }
        return array_keys($this->shards);
    }

    /** 写语句涉及的分片。 */
    private function shards_for_statement(SqlElement $statement): array
    {
        if ($this->pinnedShard !== null) {
            return [$this->pinnedShard];
        }
        if ($statement instanceof Select) {
            return $this->shards_for_select($statement);
        }
        $value = $this->shard_value_from_conditions($statement);
        if ($value !== null) {
            return [$this->resolve_shard($value)];
        }
        return array_keys($this->shards);
    }

    /** 分片键值 → 分片 ID。 */
    private function resolve_shard(mixed $value): string
    {
        $shardId = ($this->shardResolver)($value, array_keys($this->shards));
        if (!isset($this->shards[$shardId])) {
            throw PbatisException::argumentError('分片解析结果不存在：' . $shardId);
        }
        return $shardId;
    }

    /** 从 SELECT 的 WHERE 条件里提取分片键值。 */
    private function shard_value_from_select(Select $select): mixed
    {
        if ($select->where === null) {
            return null;
        }
        return $this->shard_value_from_clause($select->where);
    }

    /** 从 UPDATE / DELETE 的 WHERE 条件里提取分片键值。 */
    private function shard_value_from_conditions(SqlElement $statement): mixed
    {
        $where = null;
        if ($statement instanceof Update || $statement instanceof Delete) {
            $where = $statement->where ?? null;
        }
        if ($where === null) {
            return null;
        }
        return $this->shard_value_from_clause($where);
    }

    /** 递归在条件树里找分片键的等值条件。 */
    private function shard_value_from_clause(SqlElement $clause): mixed
    {
        if ($clause instanceof ClauseList) {
            foreach ($clause->getClauses() as $inner) {
                $value = $this->shard_value_from_clause($inner);
                if ($value !== null) {
                    return $value;
                }
            }
            return null;
        }
        if ($clause instanceof BinaryExpression) {
            $left = $clause->left;
            $right = $clause->right;
            if ($left instanceof ColumnRef && $left->getName() === $this->shardColumn) {
                if ($right instanceof Literal) {
                    return $right->text;
                }
                if ($right instanceof BindParameter) {
                    return $right->value;
                }
            }
        }
        return null;
    }

    // ---------- 一级缓存隔离 ----------

    /** 读一级缓存：跨分片找同一主键。 */
    protected function identityCacheKeys(string $entityClass, mixed $id): array
    {
        $base = parent::identityCacheKeys($entityClass, $id);
        if ($this->pinnedShard !== null) {
            return [$this->pinnedShard . '#' . $base[0]];
        }
        $keys = [];
        foreach (array_keys($this->shards) as $shardId) {
            $keys[] = $shardId . '#' . $base[0];
        }
        return $keys;
    }

    /** 写一级缓存：键里带分片，避免跨分片主键相同时互相覆盖。 */
    protected function identityCacheKey(string $entityClass, mixed $id, object $entity): string
    {
        $base = parent::identityCacheKey($entityClass, $id, $entity);
        $shardId = $this->entityShards[spl_object_id($entity)] ?? $this->pinnedShard;
        if ($shardId === null) {
            return $base;
        }
        return $shardId . '#' . $base;
    }
}
