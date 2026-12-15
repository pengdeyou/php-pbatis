<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Dialect\Dialect;

/** 删除列（破坏性：数据不可恢复）。 */
final class DropColumn extends Change
{
    public function __construct(
        public readonly string $table,
        public readonly string $column,
    ) {
    }

    public function isDestructive(): bool
    {
        return true;
    }

    public function toSql(Dialect $dialect): array
    {
        return $dialect->renderDropColumn($this->table, $this->column);
    }
}
