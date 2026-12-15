<?php

declare(strict_types=1);

namespace Pbatis\Schema;

use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Sql\ColumnRef;

/**
 * 表定义。
 *
 * <p>列可以直接挂在表上访问：{@code $users->name} 等价于 {@code $users->c->name}。
 * 为避免与列名冲突，表自身的属性一律走取值器（{@see getName()} / {@see getAlias()} /
 * {@see getMetadata()}）。</p>
 */
class Table implements \ArrayAccess
{
    /** 列访问器：{@code $table->c->id}（与 {@code $table->id} 等价）。 */
    public ColumnCollection $c;

    /** 表名。 */
    private string $tableName;

    /** 表别名（{@code alias()} 产生）。 */
    private ?string $tableAlias = null;

    /** 所属元数据。 */
    private ?MetaData $tableMetadata;

    /** @var Column[] */
    private array $columns = [];

    /** @var Index[] */
    private array $indexes = [];

    /** @var UniqueConstraint[] */
    private array $uniqueConstraints = [];

    /** @var CheckConstraint[] */
    private array $checkConstraints = [];

    public function __construct(
        string $name,
        ?MetaData $metadata = null,
        Column ...$columns
    ) {
        $this->tableName = $name;
        $this->tableMetadata = $metadata;
        $this->c = new ColumnCollection($this);
        foreach ($columns as $column) {
            $this->appendColumn($column);
        }
        // 与 PyBatis 一致：Table 构造时自动登记到 MetaData
        $this->tableMetadata?->addTable($this);
    }

    /** 表名。 */
    public function getName(): string
    {
        return $this->tableName;
    }

    /** 表别名（{@code alias()} 产生的副本才有）。 */
    public function getAlias(): ?string
    {
        return $this->tableAlias;
    }

    /** 所属元数据。 */
    public function getMetadata(): ?MetaData
    {
        return $this->tableMetadata;
    }

    /**
     * 列快捷访问：{@code $table->colName} 返回列引用。
     *
     * <p>表自身的属性（name / alias / metadata）已改为取值器，避免遮蔽同名列。</p>
     */
    public function __get(string $name): mixed
    {
        if ($name === 'c') {
            return $this->c;
        }
        // 只有登记了列定义的表才校验列名（临时构造的表没有列元数据，无从校验）
        if ($this->columns !== [] && $this->findColumn($name) === null) {
            throw new PbatisException(sprintf(
                '表 %s 没有列 "%s"（取表名请用 getName()，取别名请用 getAlias()）',
                $this->tableName,
                $name
            ));
        }
        return new ColumnRef($this, $name);
    }

    /** 是否有该列（表未登记列定义时一律视为有）。 */
    public function __isset(string $name): bool
    {
        if ($name === 'c') {
            return true;
        }
        if ($this->columns === []) {
            return true;
        }
        return $this->findColumn($name) !== null;
    }

    /**
     * 数组式取列：{@code $users['name']} 等价于 {@code $users->name}。
     *
     * <p>PHP 的 {@code .} 是字符串拼接运算符，不是属性访问，
     * 所以对象上的列只能用 {@code ->} 或 {@code []} 两种写法。</p>
     */
    public function offsetGet(mixed $offset): ColumnRef
    {
        return $this->__get((string) $offset);
    }

    /** 是否有该列。 */
    public function offsetExists(mixed $offset): bool
    {
        return $this->__isset((string) $offset);
    }

    /** 列是只读的。 */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new PbatisException('表的列是只读的，不能通过数组语法赋值：' . $offset);
    }

    /** 列是只读的。 */
    public function offsetUnset(mixed $offset): void
    {
        throw new PbatisException('表的列是只读的，不能通过数组语法删除：' . $offset);
    }

    /** 追加列。 */
    /** @deprecated 用 {@see appendColumn()} 代替。 */
    public function append_column(mixed ...$args): self
    {
        return $this->appendColumn(...$args);
    }

    public function appendColumn(Column $column): self
    {
        $this->columns[] = $column;
        return $this;
    }

    /** 追加索引。 */
    /** @deprecated 用 {@see addIndex()} 代替。 */
    public function add_index(mixed ...$args): self
    {
        return $this->addIndex(...$args);
    }

    public function addIndex(Index $index): self
    {
        $this->indexes[] = $index;
        return $this;
    }

    /** 追加唯一约束。 */
    /** @deprecated 用 {@see addUniqueConstraint()} 代替。 */
    public function add_unique_constraint(mixed ...$args): self
    {
        return $this->addUniqueConstraint(...$args);
    }

    public function addUniqueConstraint(UniqueConstraint $constraint): self
    {
        $this->uniqueConstraints[] = $constraint;
        return $this;
    }

    /** 追加检查约束。 */
    /** @deprecated 用 {@see addCheckConstraint()} 代替。 */
    public function add_check_constraint(mixed ...$args): self
    {
        return $this->addCheckConstraint(...$args);
    }

    public function addCheckConstraint(CheckConstraint $constraint): self
    {
        $this->checkConstraints[] = $constraint;
        return $this;
    }

    /** @return Column[] */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** @return string[] */
    public function getColumnNames(): array
    {
        return array_map(static fn (Column $c): string => $c->name, $this->columns);
    }

    public function findColumn(string $name): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }
        return null;
    }

    /** @return Index[] */
    public function getIndexes(): array
    {
        return $this->indexes;
    }

    /** @return UniqueConstraint[] */
    public function getUniqueConstraints(): array
    {
        return $this->uniqueConstraints;
    }

    /** @return CheckConstraint[] */
    public function getCheckConstraints(): array
    {
        return $this->checkConstraints;
    }

    /** 主键列。 */
    public function getPrimaryKey(): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->primaryKey) {
                return $column;
            }
        }
        return null;
    }

    /** 全部外键。 */
    public function getForeignKeys(): array
    {
        $keys = [];
        foreach ($this->columns as $column) {
            if ($column->foreignKey !== null) {
                $keys[] = $column->foreignKey;
            }
        }
        return $keys;
    }

    /** 表别名（返回副本，原表不变）。 */
    public function alias(string $alias): self
    {
        $copy = clone $this;
        $copy->tableAlias = $alias;
        $copy->c = new ColumnCollection($copy);
        return $copy;
    }

    /** 表的引用（用于 FROM 子句）。 */
    public function getRef(): string
    {
        return $this->tableAlias ?? $this->tableName;
    }

    /** 列引用。 */
    public function column(string $name): ColumnRef
    {
        return new ColumnRef($this, $name);
    }
}
