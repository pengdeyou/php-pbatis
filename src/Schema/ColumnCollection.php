<?php

declare(strict_types=1);

namespace Pbatis\Schema;

use Pbatis\Sql\ColumnRef;

/**
 * 列访问器：{@code $table->c->id} 返回列引用。
 *
 * <p>对应 PyBatis 的 {@code users.c.id} 写法。</p>
 */
class ColumnCollection
{
    public function __construct(private Table $table)
    {
    }

    public function __get(string $name): ColumnRef
    {
        return new ColumnRef($this->table, $name);
    }

    public function __isset(string $name): bool
    {
        return $this->table->findColumn($name) !== null;
    }

    public function offsetGet(string $name): ColumnRef
    {
        return new ColumnRef($this->table, $name);
    }

    public function offsetExists(string $name): bool
    {
        return $this->table->findColumn($name) !== null;
    }

    /** 全部列名。 */
    public function names(): array
    {
        return $this->table->getColumnNames();
    }
}
