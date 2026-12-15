<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 租户隔离列。
 *
 * <pre>{@code
 * #[TenantId]
 * #[Column('tenant_id')]
 * public ?int $tenantId = null;
 * }</pre>
 *
 * <p>插入时自动取 {@code TenantContext::get()}；所有读写自动附加租户条件。
 * 未设置租户上下文时拒绝访问租户实体，避免跨租户数据泄漏。</p>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class TenantId
{
}
