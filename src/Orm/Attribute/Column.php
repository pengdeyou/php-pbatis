<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 列映射。
 *
 * <pre>{@code
 * #[Id]
 * #[Column('id', autoincrement: true)]
 * public ?int $id = null;
 *
 * #[Column('name', length: 50, nullable: false)]
 * public string $name = '';
 * }</pre>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class Column
{
    public function __construct(
        /** 列名；不填则用属性名的下划线形式。 */
        public ?string $name = null,
        /** 类型类名（如 {@code IntegerType::class}）；不填按 PHP 属性类型推断。 */
        public ?string $type = null,
        /** 字符串长度。 */
        public ?int $length = null,
        public bool $nullable = true,
        public bool $autoincrement = false,
        public bool $unique = false,
        public mixed $default = null,
        public ?string $serverDefault = null,
        public ?string $comment = null,
        /** 外键引用，格式 {@code 表.列}。 */
        public ?string $foreignKey = null,
        public ?string $onDelete = null,
    ) {
    }
}
