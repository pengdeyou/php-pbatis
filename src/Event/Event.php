<?php

declare(strict_types=1);

namespace Pbatis\Event;

/**
 * 事件名常量。
 *
 * <p>对应 PyBatis 的 {@code EngineEvents} / {@code PoolEvents}。</p>
 */
final class Event
{
    // ---------- 执行阶段 ----------

    /** SQL 执行前（可改写 SQL）。参数：Connection、CompiledStatement。 */
    public const BEFORE_CURSOR_EXECUTE = 'before_cursor_execute';

    /** SQL 执行后。参数：Connection、CompiledStatement、Result。 */
    public const AFTER_CURSOR_EXECUTE = 'after_cursor_execute';

    /** SQL 执行出错。参数：Connection、CompiledStatement、Throwable。 */
    public const HANDLE_ERROR = 'handle_error';

    // ---------- 事务阶段 ----------

    /** 开启事务。参数：Connection。 */
    public const BEGIN = 'begin';

    /** 提交事务。参数：Connection。 */
    public const COMMIT = 'commit';

    /** 回滚事务。参数：Connection。 */
    public const ROLLBACK = 'rollback';

    /** 借出连接（高层 Connection 包装）。参数：Connection。 */
    public const ENGINE_CONNECT = 'engine_connect';

    // ---------- 连接池阶段 ----------

    /** 新建底层连接。参数：PDO。 */
    public const CONNECT = 'connect';

    /** 首次建立底层连接（区别于 CONNECT 的后续重建）。参数：PDO。 */
    public const FIRST_CONNECT = 'first_connect';

    /** 借出底层连接。参数：PDO。 */
    public const CHECKOUT = 'checkout';

    /** 归还底层连接。参数：PDO。 */
    public const CHECKIN = 'checkin';

    /** 归还时重置连接（回滚未提交事务）。参数：PDO。 */
    public const RESET = 'reset';

    /** 连接失效被丢弃。参数：PDO。 */
    public const INVALIDATE = 'invalidate';

    /** 底层连接被关闭。参数：PDO。 */
    public const CLOSE = 'close';

    /** 全部可用事件名。 */
    public const ALL = [
        self::BEFORE_CURSOR_EXECUTE,
        self::AFTER_CURSOR_EXECUTE,
        self::HANDLE_ERROR,
        self::BEGIN,
        self::COMMIT,
        self::ROLLBACK,
        self::ENGINE_CONNECT,
        self::CONNECT,
        self::FIRST_CONNECT,
        self::CHECKOUT,
        self::CHECKIN,
        self::RESET,
        self::INVALIDATE,
        self::CLOSE,
    ];
}
