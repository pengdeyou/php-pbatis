<?php

declare(strict_types=1);

namespace Pbatis\Types;

/** 大整数（BIGINT）。 */
class BigIntegerType extends AbstractType
{
    public function getName(): string
    {
        return 'BIGINT';
    }

    public function getPhpType(): string
    {
        return 'int';
    }

    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (int) $value;
    }

    public function fetch(mixed $value): mixed
    {
        return $value === null ? null : (int) $value;
    }
}
