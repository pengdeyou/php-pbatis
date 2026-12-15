<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/**
 * 存储过程 / 函数调用。
 *
 * <p>三种形态：</p>
 * <ul>
 *   <li>{@code procedure} —— {@code CALL sp_name(?, ?)}</li>
 *   <li>{@code function} —— {@code SELECT fn_name(?)}（返回标量）</li>
 *   <li>{@code table_function} —— {@code SELECT * FROM fn_name(?)}（返回结果集）</li>
 * </ul>
 *
 * <p>参数用占位符绑定，不做字符串拼接。参数类型默认按 PHP 值推断，
 * 需要精确匹配数据库签名时用 {@see ProcedureParam} 显式指定。</p>
 *
 * <pre>{@code
 * new ProcedureCall('add_order', [1, '张三'], ProcedureCall::PROCEDURE);
 * new ProcedureCall('calc_total', [1], ProcedureCall::FUNCTION);
 * new ProcedureCall('list_items', [1], ProcedureCall::TABLE_FUNCTION);
 * }</pre>
 */
final class ProcedureCall implements SqlElement
{
    /** 存储过程：{@code CALL sp(?)}。 */
    public const PROCEDURE = 'procedure';

    /** 标量函数：{@code SELECT fn(?)}。 */
    public const FUNCTION = 'function';

    /** 表函数：{@code SELECT * FROM fn(?)}。 */
    public const TABLE_FUNCTION = 'table_function';

    /**
     * @param string $name 过程 / 函数名
     * @param array<int, mixed|ProcedureParam> $params IN 参数（位置顺序）
     * @param string $mode 调用形态（PROCEDURE / FUNCTION / TABLE_FUNCTION）
     */
    public function __construct(
        public readonly string $name,
        public readonly array $params = [],
        public readonly string $mode = self::PROCEDURE,
    ) {
    }
}
