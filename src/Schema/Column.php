<?php

declare(strict_types=1);

namespace Pbatis\Schema;

use Pbatis\Types\IntegerType;
use Pbatis\Types\Type;

/** 列定义。 */
class Column
{
    public ?ForeignKey $foreignKey = null;

    public function __construct(
        public readonly string $name,
        public readonly Type $type,
        public readonly bool $primaryKey = false,
        public readonly bool $nullable = true,
        public readonly bool $autoincrement = false,
        public readonly bool $unique = false,
        public readonly mixed $default = null,
        public readonly ?string $serverDefault = null,
        public readonly ?string $comment = null,
    ) {
    }

    public static function make(string $name, Type $type, array $options = []): self
    {
        return new self(
            $name,
            $type,
            (bool) ($options['primary_key'] ?? $options['primaryKey'] ?? false),
            (bool) ($options['nullable'] ?? true),
            (bool) ($options['autoincrement'] ?? $options['autoIncrement'] ?? false),
            (bool) ($options['unique'] ?? false),
            $options['default'] ?? null,
            $options['server_default'] ?? $options['serverDefault'] ?? null,
            $options['comment'] ?? null,
        );
    }

    /** 是否为自增主键。 */
    public function isAutoIncrementPrimaryKey(): bool
    {
        return $this->primaryKey && $this->autoincrement;
    }

    /** 主键类型是否为整型（决定自增列的 DDL 写法）。 */
    public function isIntegerType(): bool
    {
        return $this->type instanceof IntegerType;
    }
}
