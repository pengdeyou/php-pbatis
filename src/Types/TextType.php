<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/** 长文本（TEXT）。 */
class TextType extends AbstractType
{
    public function getName(): string
    {
        return 'TEXT';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderTextType();
    }

    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (string) $value;
    }
}
