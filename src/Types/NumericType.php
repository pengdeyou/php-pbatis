<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/** 定点小数（DECIMAL / NUMERIC）——金额请用此类型，避免二进制浮点误差。 */
class NumericType extends AbstractType
{
    public function __construct(private int $precision = 10, private int $scale = 2)
    {
    }

    public function getName(): string
    {
        return 'NUMERIC';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getPrecision(): int
    {
        return $this->precision;
    }

    public function getScale(): int
    {
        return $this->scale;
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderNumeric($this->precision, $this->scale);
    }

    public function convert(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_float($value)) {
            return number_format($value, $this->scale, '.', '');
        }
        return (string) $value;
    }

    public function fetch(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            // 某些数据库（SQLite）会按数值精度归一化，这里补回标度
            return number_format((float) $value, $this->scale, '.', '');
        }
        return (string) $value;
    }
}
