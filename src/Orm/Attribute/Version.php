<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 乐观锁版本列。
 *
 * <pre>{@code
 * #[Version]
 * #[Column('version')]
 * public ?int $version = null;
 * }</pre>
 *
 * <p>插入时版本号初始化为 {@code initial}（默认 1）；更新时
 * {@code WHERE 主键 AND version = 旧值}，同时版本号 +1，
 * 影响行数为 0 时抛 {@code OptimisticLockException}。</p>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class Version
{
    public function __construct(
        /** 初始版本号。 */
        public int $initial = 1,
    ) {
    }
}
