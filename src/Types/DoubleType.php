<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/** 双精度浮点（DOUBLE）。 */
class DoubleType extends AbstractType
{
    public function getName(): string
    {
        return 'DOUBLE';
    }

    public function getPhpType(): string
    {
        return 'float';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderDoubleType();
    }

    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (float) $value;
    }

    public function fetch(mixed $value): mixed
    {
        return $value === null ? null : (float) $value;
    }
}
