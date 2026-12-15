<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/** JSON 文档。 */
class JsonType extends AbstractType
{
    public function getName(): string
    {
        return 'JSON';
    }

    public function getPhpType(): string
    {
        return 'array';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderJsonType();
    }

    public function convert(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return $value;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function fetch(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        return $decoded === null && json_last_error() !== JSON_ERROR_NONE ? (string) $value : $decoded;
    }
}
