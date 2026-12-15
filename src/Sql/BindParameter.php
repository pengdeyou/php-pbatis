<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Types\Type;

/** 绑定参数（编译成 {@code ?}）。 */
class BindParameter implements SqlElement
{
    public function __construct(
        public readonly mixed $value,
        public readonly ?Type $type = null,
    ) {
    }

    public static function of(mixed $value, ?Type $type = null): self
    {
        return new self($value, $type);
    }
}
