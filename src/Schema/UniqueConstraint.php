<?php

declare(strict_types=1);

namespace Pbatis\Schema;

/** 唯一约束。 */
class UniqueConstraint
{
    /** @param string[] $columns */
    public function __construct(
        public readonly array $columns,
        public readonly ?string $name = null,
    ) {
    }
}
