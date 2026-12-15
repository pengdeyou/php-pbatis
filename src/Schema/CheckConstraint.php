<?php

declare(strict_types=1);

namespace Pbatis\Schema;

/** 检查约束。 */
class CheckConstraint
{
    public function __construct(
        public readonly string $sqltext,
        public readonly ?string $name = null,
    ) {
    }
}
