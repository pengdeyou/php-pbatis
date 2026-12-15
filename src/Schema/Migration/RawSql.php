<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Dialect\Dialect;

/** 原生 SQL（用于数据订正这类无法用结构变更表达的操作）。 */
final class RawSql extends Change
{
    public function __construct(
        public readonly string $sql,
        public readonly bool $destructive = false,
    ) {
    }

    public function isDestructive(): bool
    {
        return $this->destructive;
    }

    public function toSql(Dialect $dialect): array
    {
        return [$this->sql];
    }
}
