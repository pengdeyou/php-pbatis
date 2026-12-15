<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 一对多（外键在对方表）。
 *
 * <pre>{@code
 * #[OneToMany(Book::class, mappedBy: 'author', cascade: true, cascadeDelete: true)]
 * public array $books = [];
 * }</pre>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class OneToMany
{
    public function __construct(
        /** 目标实体类。 */
        public string $target,
        /** 目标实体上的反向属性名。 */
        public string $mappedBy,
        public bool $cascade = false,
        public bool $cascadeDelete = false,
        /** 排序，如 {@code id} 或 {@code name desc}。 */
        public ?string $orderBy = null,
    ) {
    }
}
