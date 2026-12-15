<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Types\Type;

/**
 * 存储过程 / 函数的显式参数。
 *
 * <p>默认按 PHP 值推断类型；数据库签名严格（如 PostgreSQL 的函数重载）
 * 或需要区分 {@code NULL} 与字符串时，用它显式指定域类型。</p>
 *
 * <pre>{@code
 * new ProcedureParam(10, new IntegerType());
 * new ProcedureParam('2026-01-01 00:00:00', new DateTimeType());
 * }</pre>
 */
final class ProcedureParam
{
    public function __construct(
        public readonly mixed $value,
        public readonly ?Type $type = null,
    ) {
    }

    public static function of(mixed $value, ?Type $type = null): self
    {
        return new self($value, $type);
    }
}
