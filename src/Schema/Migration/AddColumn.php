<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Dialect\Dialect;
use Pbatis\Schema\Column;

/** 新增列（非破坏性）。 */
final class AddColumn extends Change
{
    public function __construct(
        public readonly string $table,
        public readonly Column $column,
    ) {
    }

    public function isDestructive(): bool
    {
        return false;
    }

    public function toSql(Dialect $dialect): array
    {
        return $dialect->renderAddColumn($this->table, $this->column);
    }
}
