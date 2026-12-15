<?php

declare(strict_types=1);

namespace Pbatis\Orm\Tenant;

/**
 * 当前租户上下文（线程/请求级静态）。
 *
 * <pre>{@code
 * TenantContext::call(42, function () use ($session) {
 *     $rows = $session->query(Order::class)->all();   // 自动带 tenant_id = 42
 * });
 * }</pre>
 */
final class TenantContext
{
    private static mixed $current = null;

    public static function set(mixed $tenantId): void
    {
        self::$current = $tenantId;
    }

    public static function get(): mixed
    {
        return self::$current;
    }

    public static function clear(): void
    {
        self::$current = null;
    }

    /** 在指定租户下执行，结束后自动恢复原值。 */
    public static function call(mixed $tenantId, callable $work): mixed
    {
        $previous = self::$current;
        self::$current = $tenantId;
        try {
            return $work();
        } finally {
            self::$current = $previous;
        }
    }
}
