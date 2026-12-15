<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Dialect\Dialect;
use Pbatis\Schema\Column;

/**
 * 修改列（改类型 / 改可空）。
 *
 * <p>改类型按破坏性处理（即使只是加宽，保守起见也要求显式放行），
 * 避免「以为安全」的类型收窄把数据截断。</p>
 */
final class AlterColumn extends Change
{
    public function __construct(
        public readonly string $table,
        public readonly string $column,
        public readonly ?Column $definition = null,
    ) {
    }

    public function isDestructive(): bool
    {
        return $this->definition !== null;
    }

    public function toSql(Dialect $dialect): array
    {
        return $dialect->renderAlterColumn($this->table, $this->column, $this->definition);
    }
}
