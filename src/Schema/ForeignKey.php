<?php

declare(strict_types=1);

namespace Pbatis\Schema;

/** 外键约束。 */
class ForeignKey
{
    public function __construct(
        public readonly string $targetTable,
        public readonly string $targetColumn,
        public readonly ?string $name = null,
        public readonly ?string $onDelete = null,
        public readonly ?string $onUpdate = null,
    ) {
    }

    /** 解析 "users.id" 形式的引用。 */
    public static function of(string $target, ?string $name = null, ?string $onDelete = null): self
    {
        $parts = explode('.', $target);
        if (count($parts) !== 2) {
            throw new \Pbatis\Orm\Exception\PbatisException(
                "外键引用格式应为 表.列，收到：" . $target);
        }
        return new self($parts[0], $parts[1], $name, $onDelete);
    }
}
