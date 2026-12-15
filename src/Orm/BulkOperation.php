<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Connection;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\Tenant\TenantContext;
use Pbatis\Schema\Table;
use Pbatis\Sql\Insert;
use Pbatis\Sql\Update;

/**
 * 批量持久化：把多条记录合并成少量 SQL 执行。
 *
 * <p>对应 PyBatis 的 {@code bulk_insert_mappings} / {@code bulk_update_mappings}。</p>
 *
 * <p><b>批量插入</b>按「列集合」分组后拼成一条多值 INSERT：</p>
 * <pre>{@code
 * INSERT INTO "users" ("name", "email") VALUES (?, ?), (?, ?)
 * }</pre>
 *
 * <p><b>批量更新</b>按「被更新的列集合」分组，用 CASE WHEN 把多行的不同值合并成
 * 一条 UPDATE（单列主键时）：</p>
 * <pre>{@code
 * UPDATE "users"
 *    SET "name" = CASE WHEN "id" = ? THEN ? WHEN "id" = ? THEN ? END
 *  WHERE "id" IN (?, ?)
 * }</pre>
 *
 * <p>复合主键无法用 {@code IN} 定位，改为逐行更新。</p>
 *
 * <p>全部只用绑定参数，不做字符串拼接。</p>
 */
final class BulkOperation
{
    /** 单条语句允许的最大绑定参数数（超出则拆批）。 */
    public const MAX_PARAMS = 900;

    public function __construct(private Session $session)
    {
    }

    // ---------- 批量插入 ----------

    /**
     * 批量插入（多值 INSERT）。
     *
     * <p>每项是「属性名 => 值」的关联数组，属性名对应实体属性或数据库列名。
     * 行按列集合分组：列集合不同的行无法合并成一条 INSERT，会拆成多条。</p>
     *
     * <pre>{@code
     * $session->bulkInsert(User::class, [
     *     ['name' => '张三', 'email' => 'a@example.com'],
     *     ['name' => '李四', 'email' => 'b@example.com'],
     * ]);
     * }</pre>
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 待插入的行
     * @return int 受影响行数
     */
    public function insert(string $entityClass, array $rows, ?Connection $connection = null): int
    {
        if ($rows === []) {
            return 0;
        }
        $metadata = $this->session->getRegistry()->metadataFor($entityClass);
        $table = $this->session->tableOf($metadata);

        // 按列集合分组：不同列集合的行无法合并为一条多值 INSERT
        $groups = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw PbatisException::argumentError(
                    '批量插入的每一项必须是关联数组，第 ' . $index . ' 项不是');
            }
            $values = $this->resolve_insert_values($metadata, $row);
            $groups[implode(',', array_keys($values))][] = $values;
        }

        $affected = 0;
        foreach ($groups as $group) {
            $columns = count($group[0] ?? []);
            foreach (array_chunk($group, $this->chunk_size($columns)) as $chunk) {
                $affected += $this->execute_insert($table, $chunk, null, $connection)->rowCount();
            }
        }
        return $affected;
    }

    /**
     * 批量插入并回填自增主键。
     *
     * <p>优先用方言的 {@code INSERT ... RETURNING}（PostgreSQL / SQLite / Oracle）精确
     * 取回全部新主键；MySQL 不支持 RETURNING，只能取首个自增值并按自增顺序推算
     * （实测 {@code lastInsertId()} 返回本次多值插入的<strong>首个</strong>自增值）。</p>
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 待插入的行
     * @return array<int, mixed> 与入参同序的新生成主键（无法取回时为空数组）
     */
    /** @deprecated 用 {@see insertWithIds()} 代替。 */
    public function insert_with_ids(mixed ...$args): array
    {
        return $this->insertWithIds(...$args);
    }

    public function insertWithIds(string $entityClass, array $rows, ?Connection $connection = null): array
    {
        if ($rows === []) {
            return [];
        }
        $metadata = $this->session->getRegistry()->metadataFor($entityClass);
        $table = $this->session->tableOf($metadata);
        $primaryKey = $metadata->getSinglePrimaryKey();
        if ($primaryKey === null || !$primaryKey->autoincrement) {
            throw PbatisException::mappingError(
                '只有单列自增主键的实体才能批量回填主键：' . $entityClass);
        }

        // 按列集合分组（显式给主键的行与数据库生成主键的行自然分开）
        $groups = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw PbatisException::argumentError(
                    '批量插入的每一项必须是关联数组，第 ' . $index . ' 项不是');
            }
            $values = $this->resolve_insert_values($metadata, $row);
            $groups[implode(',', array_keys($values))][] = [$index, $values];
        }

        $ids = [];
        foreach ($groups as $group) {
            $columns = count($group[0][1] ?? []);
            // 每组要么全部显式给主键、要么全部由数据库生成
            $explicit = array_key_exists($primaryKey->column, $group[0][1]);
            foreach (array_chunk($group, $this->chunk_size($columns)) as $chunk) {
                if ($explicit) {
                    foreach ($chunk as [$index, $values]) {
                        $ids[$index] = $values[$primaryKey->column];
                    }
                    continue;
                }
                $result = $this->execute_insert($table, array_column($chunk, 1), $primaryKey, $connection);
                $generated = $this->read_generated_ids($result, $primaryKey->column, count($chunk));
                foreach ($chunk as $offset => [$index, $_]) {
                    $ids[$index] = $generated[$offset] ?? null;
                }
            }
        }
        ksort($ids);
        return array_values($ids);
    }

    // ---------- 批量更新 ----------

    /**
     * 批量更新（按主键定位，多行合并为一条 CASE WHEN UPDATE）。
     *
     * <p>每项是「属性名 => 值」的关联数组，<b>必须包含全部主键属性</b>；
     * 其余属性为被更新的列。行按「被更新的列集合」分组：列集合不同则拆成多条。</p>
     *
     * <pre>{@code
     * $session->bulkUpdate(User::class, [
     *     ['id' => 1, 'name' => '王五'],
     *     ['id' => 2, 'name' => '赵六'],
     * ]);
     * }</pre>
     *
     * @param class-string $entityClass 实体类
     * @param array<int, array<string, mixed>> $rows 待更新的行（须含主键）
     * @return int 受影响行数
     */
    public function update(string $entityClass, array $rows, ?Connection $connection = null): int
    {
        if ($rows === []) {
            return 0;
        }
        $metadata = $this->session->getRegistry()->metadataFor($entityClass);
        $table = $this->session->tableOf($metadata);
        $primaryKeys = $metadata->getPrimaryKeyColumns();
        if ($primaryKeys === []) {
            throw PbatisException::mappingError('实体没有主键，无法批量更新：' . $entityClass);
        }

        // 按「被更新的列集合」分组
        $groups = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw PbatisException::argumentError(
                    '批量更新的每一项必须是关联数组，第 ' . $index . ' 项不是');
            }
            [$keys, $setValues] = $this->resolve_update_values($metadata, $row, $primaryKeys);
            $groups[implode(',', array_keys($setValues))][] = [$keys, $setValues];
        }

        $affected = 0;
        foreach ($groups as $group) {
            $columns = count($group[0][1] ?? []);
            // 每行消耗 2 个参数（WHEN 条件 + THEN 值），IN 列表再消耗 1 个
            foreach (array_chunk($group, $this->chunk_size($columns * 2 + 1)) as $chunk) {
                $affected += $this->execute_update($metadata, $table, $primaryKeys, $chunk, $connection);
            }
        }
        return $affected;
    }

    // ---------- 实体级批量 ----------

    /**
     * 批量保存实体：有主键的走批量更新，无主键的走批量插入。
     *
     * <p>对应 PyBatis 的 {@code bulk_save_objects}。按（实体类, 是否更新）分组，
     * 分组后再按「列集合」拆分成多条 SQL。</p>
     *
     * <pre>{@code
     * $session->bulkSave([
     *     new User(['name' => '张三']),   // 无主键 → 插入
     *     $existing,                       // 有主键 → 更新
     * ]);
     * }</pre>
     *
     * @param object[] $entities 待保存的实体
     * @return int 受影响行数
     */
    public function save(array $entities): int
    {
        if ($entities === []) {
            return 0;
        }
        $inserts = [];
        $updates = [];
        foreach ($entities as $index => $entity) {
            if (!is_object($entity)) {
                throw PbatisException::argumentError(
                    '批量保存的每一项必须是实体对象，第 ' . $index . ' 项不是');
            }
            $metadata = $this->session->getRegistry()->metadataFor($entity::class);
            if ($this->has_primary_key($metadata, $entity)) {
                $updates[] = $entity;
            } else {
                $inserts[] = $entity;
            }
        }

        $affected = 0;
        if ($inserts !== []) {
            $affected += $this->save_entities($inserts, false);
        }
        if ($updates !== []) {
            $affected += $this->save_entities($updates, true);
        }
        return $affected;
    }

    /**
     * 批量删除实体。
     *
     * <p>启用逻辑删除时改为批量置位标记列；复合主键与 JOINED 继承退化为逐条处理。</p>
     *
     * @param object[] $entities 待删除的实体（须含主键值）
     * @return int 受影响行数
     */
    public function remove(array $entities): int
    {
        if ($entities === []) {
            return 0;
        }
        $affected = 0;
        foreach ($this->group_entities($entities) as [$metadata, $group]) {
            $affected += $this->remove_group($metadata, $group);
        }
        return $affected;
    }

    /**
     * 批量保存并返回各实体的主键值（与入参同序）。
     *
     * @param object[] $entities 待保存的实体
     * @return array<int, mixed> 主键值列表
     */
    /** @deprecated 用 {@see saveAndGetIds()} 代替。 */
    public function save_and_get_ids(mixed ...$args): array
    {
        return $this->saveAndGetIds(...$args);
    }

    public function saveAndGetIds(array $entities): array
    {
        $this->save($entities);
        $ids = [];
        foreach ($entities as $entity) {
            $metadata = $this->session->getRegistry()->metadataFor($entity::class);
            $primaryKey = $metadata->getSinglePrimaryKey();
            $ids[] = $primaryKey === null
                ? null
                : $this->session->propertyValue($entity, $primaryKey->property);
        }
        return $ids;
    }

    // ---------- 内部：实体级 ----------

    /**
     * 批量保存一组实体（同一实体类）。
     *
     * @param object[] $entities
     * @param bool $isUpdate true=更新（按主键定位），false=插入
     */
    private function save_entities(array $entities, bool $isUpdate): int
    {
        $affected = 0;
        foreach ($this->group_entities($entities) as [$metadata, $group]) {
            $affected += $isUpdate
                ? $this->update_entities($metadata, $group)
                : $this->insert_entities($metadata, $group);
        }
        return $affected;
    }

    /**
     * 按实体类分组（保持入参顺序）。
     *
     * @param object[] $entities
     * @return array<int, array{0: EntityMetadata, 1: object[]}>
     */
    private function group_entities(array $entities): array
    {
        $groups = [];
        foreach ($entities as $entity) {
            $metadata = $this->session->getRegistry()->metadataFor($entity::class);
            $key = $metadata->entityClass;
            if (!isset($groups[$key])) {
                $groups[$key] = [$metadata, []];
            }
            $groups[$key][1][] = $entity;
        }
        return array_values($groups);
    }

    /**
     * 批量插入一组实体。
     *
     * @param object[] $entities
     */
    private function insert_entities(EntityMetadata $metadata, array $entities): int
    {
        $table = $this->session->tableOf($metadata);
        $primaryKey = $metadata->getSinglePrimaryKey();

        // 拆成「数据库生成主键」与「显式主键」两组（列集合不同，无法合并）
        $generated = [];
        $explicit = [];
        foreach ($entities as $entity) {
            $values = $this->session->prepareEntityInsert($entity, $metadata);
            $entry = [$entity, $values, $this->session->bulkGroupKey($entity)];
            if ($primaryKey !== null
                && $primaryKey->autoincrement
                && !array_key_exists($primaryKey->column, $values)) {
                $generated[] = $entry;
            } else {
                $explicit[] = $entry;
            }
        }

        $affected = 0;
        // 主键由数据库生成的一组：批量插入后回填主键（按分组键分片执行）
        foreach ($this->group_by_key($generated) as $group) {
            $connection = $this->session->bulkConnectionFor($group[0][0]);
            foreach (array_chunk($group, $this->chunk_size(count($group[0][1] ?? []))) as $chunk) {
                $result = $this->execute_insert(
                    $table,
                    array_column($chunk, 1),
                    $primaryKey,
                    $connection
                );
                $affected += $result->rowCount();
                $ids = $this->read_generated_ids($result, $primaryKey->column, count($chunk));
                foreach ($chunk as $offset => [$entity, $_]) {
                    if (isset($ids[$offset])) {
                        $this->session->setPropertyValue($entity, $primaryKey->property, $ids[$offset]);
                    }
                    $this->session->registerPersisted($entity, $metadata);
                }
            }
        }
        // 显式主键的一组：直接批量插入
        foreach ($this->group_by_key($explicit) as $group) {
            $connection = $this->session->bulkConnectionFor($group[0][0]);
            foreach (array_chunk($group, $this->chunk_size(count($group[0][1] ?? []))) as $chunk) {
                $result = $this->execute_insert($table, array_column($chunk, 1), null, $connection);
                $affected += $result->rowCount();
                foreach ($chunk as [$entity, $_]) {
                    $this->session->registerPersisted($entity, $metadata);
                }
            }
        }
        return $affected;
    }

    /**
     * 按分组键把条目拆成组（分片会话下同组必须落在同一分片）。
     *
     * @param array<int, array{0: object, 1: array, 2: string}> $entries
     * @return array<int, array<int, array{0: object, 1: array, 2: string}>>
     */
    private function group_by_key(array $entries): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            $groups[$entry[2]][] = $entry;
        }
        return array_values($groups);
    }

    /**
     * 批量更新一组实体（按主键定位）。
     *
     * @param object[] $entities
     */
    private function update_entities(EntityMetadata $metadata, array $entities): int
    {
        $primaryKeys = $metadata->getPrimaryKeyColumns();
        if ($primaryKeys === []) {
            throw PbatisException::mappingError('实体没有主键，无法批量更新：' . $metadata->entityClass);
        }

        $rows = [];
        $groups = [];
        foreach ($entities as $entity) {
            $values = [];
            foreach ($metadata->columns as $column) {
                if ($column->primaryKey) {
                    continue;
                }
                if ($this->session->isManagedColumn($metadata, $column)) {
                    continue;
                }
                $value = $this->session->propertyValue($entity, $column->property);
                $values[$column->column] = $value === null ? null : $column->type->convert($value);
            }
            $row = [];
            foreach ($primaryKeys as $primaryKey) {
                $value = $this->session->propertyValue($entity, $primaryKey->property);
                $row[$primaryKey->column] = $value === null ? null : $primaryKey->type->convert($value);
            }
            $row += $values;
            $rows[] = $row;
            $groups[$this->session->bulkGroupKey($entity)][] = $row;
        }
        // 分片会话下按分组键分片执行（同一分片合成一条 CASE WHEN UPDATE）
        $affected = 0;
        foreach ($groups as $groupRows) {
            $affected += $this->update($metadata->entityClass, $groupRows);
        }
        return $affected;
    }

    /**
     * 批量删除一组实体。
     *
     * @param object[] $entities
     */
    private function remove_group(EntityMetadata $metadata, array $entities): int
    {
        $primaryKeys = $metadata->getPrimaryKeyColumns();
        if ($primaryKeys === []) {
            throw PbatisException::mappingError('实体没有主键，无法批量删除：' . $metadata->entityClass);
        }
        foreach ($entities as $entity) {
            foreach ($primaryKeys as $primaryKey) {
                if ($this->session->propertyValue($entity, $primaryKey->property) === null) {
                    throw PbatisException::mappingError(
                        '实体没有主键值，拒绝执行删除：' . $metadata->entityClass);
                }
            }
        }

        // 复合主键 / JOINED 继承：IN 条件无法表达，逐条处理
        if (count($primaryKeys) > 1 || $metadata->isJoined()) {
            $affected = 0;
            foreach ($entities as $entity) {
                $this->session->delete($entity);
                $affected++;
            }
            $this->session->flush();
            return $affected;
        }

        $table = $this->session->tableOf($metadata);
        $primaryKey = $primaryKeys[0];

        // 分片会话下按分组键分片删除（同一分片合成一条 IN 删除）
        $groups = [];
        foreach ($entities as $entity) {
            $groups[$this->session->bulkGroupKey($entity)][] = $entity;
        }

        $affected = 0;
        foreach ($groups as $groupEntities) {
            $connection = $this->session->bulkConnectionFor($groupEntities[0]);
            $ids = [];
            foreach ($groupEntities as $entity) {
                $ids[] = $this->session->propertyValue($entity, $primaryKey->property);
            }

            if ($metadata->softDeleteColumn !== null) {
                $update = new Update($table);
                $update->set(
                    $metadata->softDeleteColumn->column,
                    $metadata->softDeleteColumn->type->convert($metadata->softDeleteValue)
                );
                $update->where($table->column($primaryKey->column)->in($ids));
                $tenant = $this->session->tenantCondition($metadata, $table);
                if ($tenant !== null) {
                    $update->where($tenant);
                }
                $affected += $connection->execute($update)->rowCount();
                foreach ($groupEntities as $entity) {
                    $this->session->setPropertyValue(
                        $entity,
                        $metadata->softDeleteColumn->property,
                        $metadata->softDeleteColumn->type->fetch($metadata->softDeleteValue)
                    );
                }
                continue;
            }

            $delete = new \Pbatis\Sql\Delete($table);
            $delete->where($table->column($primaryKey->column)->in($ids));
            $tenant = $this->session->tenantCondition($metadata, $table);
            if ($tenant !== null) {
                $delete->where($tenant);
            }
            $affected += $connection->execute($delete)->rowCount();
        }
        return $affected;
    }

    /**
     * 实体是否已带主键值。
     */
    private function has_primary_key(EntityMetadata $metadata, object $entity): bool
    {
        if ($metadata->primaryKeys === []) {
            return false;
        }
        foreach ($metadata->primaryKeys as $property) {
            if ($this->session->propertyValue($entity, $property) === null) {
                return false;
            }
        }
        return true;
    }

    // ---------- 内部：映射级 ----------

    /**
     * 解析插入值：属性名 → 数据库列名，并补齐托管列（租户 / 版本 / 审计 / 鉴别器）。
     *
     * @return array<string, mixed> 列名 => 值
     */
    private function resolve_insert_values(EntityMetadata $metadata, array $row): array
    {
        $values = [];
        foreach ($row as $property => $value) {
            $column = $metadata->findColumn((string) $property);
            if ($column === null) {
                throw PbatisException::mappingError(
                    '实体 ' . $metadata->entityClass . ' 没有列 ' . $property);
            }
            // 自增主键未显式给值时不写入，交给数据库生成
            if ($column->autoincrement && $value === null) {
                continue;
            }
            $values[$column->column] = $value === null ? null : $column->type->convert($value);
        }

        // 托管列补默认值
        if ($metadata->tenantColumn !== null
            && !array_key_exists($metadata->tenantColumn->column, $values)
            && TenantContext::get() !== null) {
            $values[$metadata->tenantColumn->column] = $metadata->tenantColumn->type
                ->convert(TenantContext::get());
        }
        if ($metadata->versionColumn !== null && !array_key_exists($metadata->versionColumn->column, $values)) {
            $values[$metadata->versionColumn->column] = $metadata->versionColumn->type
                ->convert($metadata->versionInitial);
        }
        $now = new \DateTimeImmutable();
        foreach ([$metadata->createdAtColumn, $metadata->updatedAtColumn] as $audit) {
            if ($audit !== null && !array_key_exists($audit->column, $values)) {
                $values[$audit->column] = $audit->type->convert($now->format('Y-m-d H:i:s'));
            }
        }
        // SINGLE_TABLE 继承：写入鉴别器值
        if ($metadata->discriminatorColumn !== null
            && $metadata->discriminatorValue !== null
            && !array_key_exists($metadata->discriminatorColumn->column, $values)) {
            $values[$metadata->discriminatorColumn->column] = $metadata->discriminatorValue;
        }
        return $values;
    }

    /**
     * 解析更新值：拆出主键值与待更新列。
     *
     * @param ColumnMetadata[] $primaryKeys 主键列
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [主键值, 待更新列]
     */
    private function resolve_update_values(
        EntityMetadata $metadata,
        array $row,
        array $primaryKeys
    ): array {
        $keys = [];
        $setValues = [];
        $primaryKeyNames = [];
        foreach ($primaryKeys as $primaryKey) {
            $primaryKeyNames[$primaryKey->column] = $primaryKey;
        }

        foreach ($row as $property => $value) {
            $column = $metadata->findColumn((string) $property);
            if ($column === null) {
                throw PbatisException::mappingError(
                    '实体 ' . $metadata->entityClass . ' 没有列 ' . $property);
            }
            if (isset($primaryKeyNames[$column->column])) {
                $keys[$column->column] = $value === null ? null : $column->type->convert($value);
                continue;
            }
            // 逻辑删除标记列不在批量更新中直接改写
            if ($metadata->softDeleteColumn !== null
                && $metadata->softDeleteColumn->column === $column->column) {
                continue;
            }
            $setValues[$column->column] = $value === null ? null : $column->type->convert($value);
        }

        foreach ($primaryKeyNames as $columnName => $primaryKey) {
            if (!array_key_exists($columnName, $keys) || $keys[$columnName] === null) {
                throw PbatisException::mappingError(
                    '批量更新的行缺少主键值：' . $metadata->entityClass . '.' . $primaryKey->property);
            }
        }
        if ($setValues === []) {
            throw PbatisException::argumentError('批量更新的行没有可更新的列');
        }
        return [$keys, $setValues];
    }

    /**
     * 执行一条多值 INSERT。
     *
     * @param array<int, array<string, mixed>> $chunk 同一列集合的一组行
     * @param ColumnMetadata|null $primaryKey 需要回填主键时传入
     * @return \Pbatis\Result 执行结果（带回填主键时结果行内含主键列）
     */
    private function execute_insert(
        Table $table,
        array $chunk,
        ?ColumnMetadata $primaryKey = null,
        ?Connection $connection = null
    ): \Pbatis\Result {
        if ($chunk === []) {
            return new \Pbatis\Result();
        }
        $insert = new Insert($table);
        foreach ($chunk as $row) {
            $insert->values($row);
        }
        $useReturning = $primaryKey !== null
            && $this->session->getEngine()->getDialect()->supportsBulkReturning();
        if ($useReturning) {
            $insert->returning($table->column($primaryKey->column));
        }
        return ($connection ?? $this->session->bulkConnectionFor())->execute($insert);
    }

    /**
     * 读取一批新生成的主键。
     *
     * <p>{@code RETURNING} 可用时直接读结果行；不可用时退化为 {@code lastInsertId()}。
     * 各库语义不同（实测）：MySQL 返回本次多值插入的<strong>首个</strong>自增值，
     * SQLite / PostgreSQL 返回<strong>末个</strong>，据此反推整批。</p>
     *
     * @return array<int, mixed> 主键列表
     */
    private function read_generated_ids(
        \Pbatis\Result $result,
        string $column,
        int $count
    ): array {
        // RETURNING 路径：结果行内含主键列
        $ids = [];
        foreach ($result->all() as $row) {
            if (array_key_exists($column, $row)) {
                $ids[] = $row[$column];
            }
        }
        if (count($ids) === $count) {
            return $ids;
        }

        $last = $result->lastInsertId();
        if ($last === null) {
            return [];
        }
        $base = (int) $last;
        // 无 RETURNING 时：MySQL 给首个自增值（偏移 0），SQLite / PG 给末个（偏移 count-1）
        $offset = $this->session->getEngine()->getDialect()->supportsBulkReturning()
            ? $count - 1
            : 0;
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $base - $offset + $i;
        }
        return $ids;
    }

    /**
     * 执行一条 CASE WHEN 批量更新（单列主键时合并为一条语句）。
     *
     * @param ColumnMetadata[] $primaryKeys 主键列
     * @param array<int, array{0: array<string, mixed>, 1: array<string, mixed>}> $chunk
     */
    private function execute_update(
        EntityMetadata $metadata,
        Table $table,
        array $primaryKeys,
        array $chunk,
        ?Connection $connection = null
    ): int {
        if ($chunk === []) {
            return 0;
        }
        $connection = $connection ?? $this->session->bulkConnectionFor();
        $singleKey = count($primaryKeys) === 1 ? $primaryKeys[0] : null;

        if ($singleKey === null) {
            // 复合主键无法用 IN 定位，逐行更新
            $affected = 0;
            foreach ($chunk as [$keys, $setValues]) {
                $update = new Update($table);
                foreach ($setValues as $columnName => $value) {
                    $update->set($columnName, $value);
                }
                foreach ($primaryKeys as $primaryKey) {
                    $update->where($table->column($primaryKey->column)->eq($keys[$primaryKey->column]));
                }
                $affected += $this->apply_tenant($connection, $metadata, $table, $update);
            }
            return $affected;
        }

        // 单列主键：一条 CASE WHEN UPDATE 覆盖整批
        $update = new Update($table);
        foreach ($chunk[0][1] as $columnName => $_) {
            $cases = [];
            foreach ($chunk as [$keys, $setValues]) {
                $cases[] = [
                    $table->column($singleKey->column)->eq($keys[$singleKey->column]),
                    $setValues[$columnName],
                ];
            }
            $update->setCase($columnName, $cases);
        }
        $keyValues = [];
        foreach ($chunk as [$keys, $_]) {
            $keyValues[] = $keys[$singleKey->column];
        }
        $update->where($table->column($singleKey->column)->in($keyValues));
        return $this->apply_tenant($connection, $metadata, $table, $update);
    }

    /**
     * 附加租户条件并执行。
     */
    private function apply_tenant(
        \Pbatis\Connection $connection,
        EntityMetadata $metadata,
        Table $table,
        Update $update
    ): int {
        $tenant = $this->session->tenantCondition($metadata, $table);
        if ($tenant !== null) {
            $update->where($tenant);
        }
        return $connection->execute($update)->rowCount();
    }

    /**
     * 每条语句放多少行（受绑定参数上限约束）。
     *
     * @param int $paramsPerRow 每行消耗的绑定参数数
     */
    private function chunk_size(int $paramsPerRow): int
    {
        if ($paramsPerRow <= 0) {
            return 1;
        }
        return max(1, intdiv(self::MAX_PARAMS, $paramsPerRow));
    }
}
