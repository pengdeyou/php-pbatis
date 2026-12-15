<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 更新时间审计列（插入与更新时自动填充）。
 *
 * <pre>{@code
 * #[UpdatedAt]
 * #[Column('updated_at')]
 * public ?string $updatedAt = null;
 * }</pre>
 *
 * <p>列类型固定为 DATETIME；属性可以是 {@code ?string}（{@code Y-m-d H:i:s}）
 * 或 {@code ?\DateTimeInterface}。</p>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class UpdatedAt
{
}
