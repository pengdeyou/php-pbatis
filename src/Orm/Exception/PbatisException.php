<?php

declare(strict_types=1);

namespace Pbatis\Orm\Exception;

use RuntimeException;

/**
 * pbatis 统一异常。
 *
 * <p>对应 PyBatis 的各类 SQLAlchemy 异常，按「参数 / 映射 / 数据库 / 事务」四类划分。</p>
 */
class PbatisException extends RuntimeException
{
    /** 参数错误。 */
    public static function argumentError(string $message): self
    {
        return new self($message);
    }

    /** 映射错误（实体元数据不合法）。 */
    public static function mappingError(string $message): self
    {
        return new self($message);
    }

    /** 数据库错误。 */
    public static function databaseError(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, 0, $previous);
    }

    /** 事务状态错误。 */
    public static function invalidTransactionState(string $message): self
    {
        return new self($message);
    }

    /** 连接池耗尽（借出超时）。 */
    public static function poolTimeout(int $maxSize, float $seconds): self
    {
        return new self("连接池已耗尽（上限 {$maxSize}），等待 {$seconds} 秒仍未取得连接");
    }

    /** 找不到对象。 */
    public static function noSuchTable(string $name): self
    {
        return new self("数据库中不存在表 " . $name);
    }

    /** 未找到方言。 */
    public static function noSuchDialect(string $name): self
    {
        return new self("未知的方言：" . $name);
    }
}
