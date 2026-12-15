<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Types\Type;

/** 列元数据。 */
class ColumnMetadata
{
    public function __construct(
        public readonly string $property,
        public readonly string $column,
        public readonly Type $type,
        public readonly bool $nullable = true,
        public readonly bool $primaryKey = false,
        public readonly bool $autoincrement = false,
        public readonly bool $unique = false,
        public readonly mixed $default = null,
        public readonly ?string $foreignKey = null,
    ) {
    }
}
