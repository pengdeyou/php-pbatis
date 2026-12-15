<?php

declare(strict_types=1);

namespace Pbatis\Types;

/** 小整数（SMALLINT）。 */
class SmallIntegerType extends AbstractType
{
    public function getName(): string
    {
        return 'SMALLINT';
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
