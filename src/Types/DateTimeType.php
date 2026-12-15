<?php

declare(strict_types=1);

namespace Pbatis\Types;

use DateTimeImmutable;
use DateTimeInterface;
use Pbatis\Dialect\Dialect;

/** 日期时间（DATETIME / TIMESTAMP）。 */
class DateTimeType extends AbstractType
{
    public function getName(): string
    {
        return 'DATETIME';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderDateTimeType();
    }

    public function convert(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        return (string) $value;
    }

    public function fetch(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        return (string) $value;
    }
}
