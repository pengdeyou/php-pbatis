<?php

declare(strict_types=1);

namespace Pbatis\Schema;

/** 索引。 */
class Index
{
    /** @param string[] $columns 列名列表 */
    public function __construct(
        public readonly string $name,
        public readonly array $columns,
        public readonly bool $unique = false,
    ) {
    }

    public static function of(string $name, array $columns, bool $unique = false): self
    {
        return new self($name, $columns, $unique);
    }
}
