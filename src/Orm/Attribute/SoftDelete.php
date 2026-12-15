<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 逻辑删除标记列。
 *
 * <pre>{@code
 * #[SoftDelete]
 * #[Column('deleted', type: BooleanType::class)]
 * public ?bool $deleted = null;
 * }</pre>
 *
 * <p>删除时把该列置为 {@code deletedValue}（默认 true）而不是物理删除；
 * 所有查询自动附加 {@code 列 = activeValue}（默认 false）过滤条件。</p>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class SoftDelete
{
    public function __construct(
        /** 删除后的取值。 */
        public mixed $deletedValue = true,
        /** 未删除（存活）时的取值。 */
        public mixed $activeValue = false,
    ) {
    }
}
