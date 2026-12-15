<?php

declare(strict_types=1);

namespace Pbatis\Types;

use DateTimeInterface;

/** 时间（TIME）。 */
class TimeType extends AbstractType
{
    public function getName(): string
    {
        return 'TIME';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function convert(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('H:i:s');
        }
        return (string) $value;
    }

    public function fetch(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('H:i:s');
        }
        return (string) $value;
    }
}
