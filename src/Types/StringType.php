<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/** 变长字符串（VARCHAR）。 */
class StringType extends AbstractType
{
    public function __construct(private int $length = 255)
    {
    }

    public function getName(): string
    {
        return 'VARCHAR';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getLength(): int
    {
        return $this->length;
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderVarchar($this->length);
    }

    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (string) $value;
    }
}
