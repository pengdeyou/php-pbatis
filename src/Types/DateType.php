<?php

declare(strict_types=1);

namespace Pbatis\Types;

use DateTimeInterface;

/** 日期（DATE）。 */
class DateType extends AbstractType
{
    public function getName(): string
    {
        return 'DATE';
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
            return $value->format('Y-m-d');
        }
        return (string) $value;
    }

    public function fetch(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return (string) $value;
    }
}
