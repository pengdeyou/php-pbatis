<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Schema\ColumnCollection;
use Pbatis\Schema\Table;
use Pbatis\Sql\ColumnRef;

/**
 * 实体列访问器：把列引用路由到其所属的物理表。
 *
 * <p>JOINED 继承下，继承列在根表、子类列在子表；此访问器让
 * {@code $table->c->bonus} 生成 {@code "child_table"."bonus"} 而非根表前缀。</p>
 */
final class EntityColumnCollection extends ColumnCollection
{
    /**
     * @param array<string, Table> $byColumn 列名 → 物理表
     */
    public function __construct(
        private Table $defaultTable,
        private array $byColumn,
    ) {
        parent::__construct($defaultTable);
    }

    public function __get(string $name): ColumnRef
    {
        return new ColumnRef($this->byColumn[$name] ?? $this->defaultTable, $name);
    }
}
