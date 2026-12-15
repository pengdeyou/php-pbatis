<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Schema\Column as SchemaColumn;
use Pbatis\Schema\ForeignKey;
use Pbatis\Schema\Table;

/** 实体元数据。 */
class EntityMetadata
{
    /**
     * @param class-string $entityClass
     * @param array<string, ColumnMetadata> $columns       属性名 → 列元数据
     * @param array<string, RelationshipMetadata> $relationships 属性名 → 关系元数据
     * @param string[] $primaryKeys 主键属性名
     */
    public function __construct(
        public readonly string $entityClass,
        public readonly string $tableName,
        public readonly array $columns,
        public readonly array $relationships,
        public readonly array $primaryKeys,
        /** 乐观锁版本列。 */
        public readonly ?ColumnMetadata $versionColumn = null,
        /** 版本号初始值。 */
        public readonly int $versionInitial = 1,
        /** 逻辑删除标记列。 */
        public readonly ?ColumnMetadata $softDeleteColumn = null,
        /** 逻辑删除后的取值。 */
        public readonly mixed $softDeleteValue = null,
        /** 未删除时的取值。 */
        public readonly mixed $activeValue = null,
        /** 创建时间审计列。 */
        public readonly ?ColumnMetadata $createdAtColumn = null,
        /** 更新时间审计列。 */
        public readonly ?ColumnMetadata $updatedAtColumn = null,
        /** 租户隔离列。 */
        public readonly ?ColumnMetadata $tenantColumn = null,
        /** 继承策略（JOINED / SINGLE_TABLE）。 */
        public readonly ?string $inheritanceStrategy = null,
        /** 鉴别器列（仅根实体有）。 */
        public readonly ?ColumnMetadata $discriminatorColumn = null,
        /** 当前实体的鉴别器取值。 */
        public readonly ?string $discriminatorValue = null,
        /** 继承根实体类名。 */
        public readonly ?string $rootEntityClass = null,
        /** 继承根表名（JOINED）。 */
        public readonly ?string $rootTableName = null,
        /** 属性名 → 物理表名（JOINED 用）。 */
        public readonly array $propertyTables = [],
    ) {
    }

    public function getColumn(string $property): ?ColumnMetadata
    {
        return $this->columns[$property] ?? null;
    }

    /** 按属性名或列名查找列元数据。 */
    public function findColumn(string $propertyOrColumn): ?ColumnMetadata
    {
        if (isset($this->columns[$propertyOrColumn])) {
            return $this->columns[$propertyOrColumn];
        }
        foreach ($this->columns as $column) {
            if ($column->column === $propertyOrColumn) {
                return $column;
            }
        }
        return null;
    }

    public function getRelationship(string $property): ?RelationshipMetadata
    {
        return $this->relationships[$property] ?? null;
    }

    /** @return string[] 列名列表 */
    public function getColumnNames(): array
    {
        return array_map(static fn (ColumnMetadata $c): string => $c->column, array_values($this->columns));
    }

    /** 单一主键（复合主键返回 null）。 */
    public function getSinglePrimaryKey(): ?ColumnMetadata
    {
        if (count($this->primaryKeys) !== 1) {
            return null;
        }
        return $this->columns[$this->primaryKeys[0]] ?? null;
    }

    public function isCompositeKey(): bool
    {
        return count($this->primaryKeys) > 1;
    }

    /** 全部主键列。 */
    public function getPrimaryKeyColumns(): array
    {
        $columns = [];
        foreach ($this->primaryKeys as $property) {
            $column = $this->columns[$property] ?? null;
            if ($column !== null) {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    /** 是否启用逻辑删除。 */
    public function isSoftDelete(): bool
    {
        return $this->softDeleteColumn !== null;
    }

    /** 是否启用乐观锁。 */
    public function hasVersion(): bool
    {
        return $this->versionColumn !== null;
    }

    /** 是否使用 JOINED 继承。 */
    public function isJoined(): bool
    {
        return $this->inheritanceStrategy === 'JOINED';
    }

    /** 是否使用 SINGLE_TABLE 继承。 */
    public function isSingleTable(): bool
    {
        return $this->inheritanceStrategy === 'SINGLE_TABLE';
    }

    /** 是否为继承根实体。 */
    public function isInheritanceRoot(): bool
    {
        return $this->inheritanceStrategy !== null && $this->rootEntityClass === null;
    }

    /** 属性所属的物理表。 */
    public function tableOfProperty(string $property): ?string
    {
        return $this->propertyTables[$property] ?? null;
    }

    /**
     * 构建物理表定义（按表名索引）。
     *
     * <p>普通实体与 SINGLE_TABLE 返回单表；JOINED 返回根表 + 各子表，
     * 子表主键作为指向根表的外键（非自增）。</p>
     *
     * @return array<string, Table>
     */
    /** @deprecated 用 {@see physicalTables()} 代替。 */
    public function physical_tables(mixed ...$args): array
    {
        return $this->physicalTables(...$args);
    }

    public function physicalTables(): array
    {
        $tables = [];
        $build = static function (string $name, array $columns, bool $isRoot, ?string $rootTable): Table {
            $table = new Table($name);
            foreach ($columns as $column) {
                $foreignKey = null;
                $autoincrement = $column->autoincrement;
                if (!$isRoot && $rootTable !== null && $column->primaryKey) {
                    // JOINED 子表主键复用根表主键值，不自增
                    $autoincrement = false;
                    $foreignKey = new ForeignKey($rootTable, $column->column, null, 'CASCADE');
                }
                $schemaColumn = new SchemaColumn(
                    $column->column,
                    $column->type,
                    $column->primaryKey,
                    $isRoot ? $column->nullable : true,
                    $autoincrement,
                    $column->unique,
                    $column->default,
                );
                $schemaColumn->foreignKey = $foreignKey;
                $table->appendColumn($schemaColumn);
            }
            return $table;
        };

        if (!$this->isJoined()) {
            $columns = $this->columns;
            if ($this->isInheritanceRoot() && $this->discriminatorColumn !== null) {
                $columns['__discriminator'] = $this->discriminatorColumn;
            }
            $tables[$this->tableName] = $build($this->tableName, $columns, true, null);
            return $tables;
        }

        // JOINED：按 propertyTables 分组
        $groups = [];
        foreach ($this->columns as $property => $column) {
            $groups[$this->propertyTables[$property] ?? $this->tableName][$property] = $column;
        }
        foreach ($groups as $name => $columns) {
            $isRoot = $name === $this->rootTableName;
            if ($isRoot && $this->discriminatorColumn !== null) {
                $columns['__discriminator'] = $this->discriminatorColumn;
            }
            if (!$isRoot) {
                // JOINED 子表必须带主键列（复用根表主键值，作为外键）
                foreach ($this->getPrimaryKeyColumns() as $pk) {
                    $exists = false;
                    foreach ($columns as $existing) {
                        if ($existing->column === $pk->column) {
                            $exists = true;
                            break;
                        }
                    }
                    if (!$exists) {
                        $columns['__pk_' . $pk->property] = $pk;
                    }
                }
            }
            $tables[$name] = $build($name, $columns, $isRoot, $this->rootTableName);
        }
        return $tables;
    }

    /** 按数据库列名查找列元数据。 */
    public function findColumnByDbName(string $columnName): ?ColumnMetadata
    {
        foreach ($this->columns as $column) {
            if ($column->column === $columnName) {
                return $column;
            }
        }
        return null;
    }

    /** JOINED 实体涉及的物理表（根表在前）。 */
    public function physicalTableNames(): array
    {
        if (!$this->isJoined()) {
            return [$this->tableName];
        }
        $names = [];
        foreach ($this->propertyTables as $table) {
            if (!in_array($table, $names, true)) {
                $names[] = $table;
            }
        }
        // 根表必须在最前（插入顺序）
        if ($this->rootTableName !== null) {
            $names = array_merge(
                [$this->rootTableName],
                array_values(array_diff($names, [$this->rootTableName]))
            );
        }
        return $names;
    }
}
