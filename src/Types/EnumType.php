<?php

declare(strict_types=1);

namespace Pbatis\Types;

use BackedEnum;
use Pbatis\Dialect\Dialect;

/** 枚举（映射 PHP 枚举的标量值）。 */
class EnumType extends AbstractType
{
    /** @param class-string<BackedEnum> $enumClass */
    public function __construct(private string $enumClass)
    {
    }

    public function getName(): string
    {
        return 'ENUM';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getEnumClass(): string
    {
        return $this->enumClass;
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderVarchar(64);
    }

    public function convert(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        return $value;
    }

    public function fetch(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        $enumClass = $this->enumClass;
        if (is_a($enumClass, BackedEnum::class, true) && is_scalar($value)) {
            try {
                return $enumClass::from($value);
            } catch (\Throwable) {
                return $value;
            }
        }
        return $value;
    }
}
