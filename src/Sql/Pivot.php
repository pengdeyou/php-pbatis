<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/**
 * 数据透视（PIVOT）定义。
 *
 * <p>刻意不用 SQL Server / Oracle 的原生 PIVOT 语法（需要预先枚举分类值且无法绑定参数），
 * 改为可移植写法：每个分类渲染成一个聚合列
 * {@code AGG(CASE WHEN 透视列 = ? THEN 值列 END) AS 分类}。</p>
 *
 * <p>未命中分类的行取值为 NULL（同原生 PIVOT），需要 0 值请自行
 * {@code coalesce(..., 0)}。</p>
 */
class Pivot implements SqlElement
{
    /**
     * @param SqlElement $valueColumn 值列（被聚合的列）
     * @param array $categories 分类值列表（标量，按绑定参数传入）
     * @param string $aggregate 聚合函数名（COUNT / SUM / AVG / MAX / MIN）
     * @param SqlElement|null $pivotColumn 透视列；为空时取第一个 GROUP BY 列
     */
    public function __construct(
        public readonly SqlElement $valueColumn,
        public readonly array $categories,
        public readonly string $aggregate = 'SUM',
        public readonly ?SqlElement $pivotColumn = null,
    ) {
        if ($categories === []) {
            throw new \Pbatis\Orm\Exception\PbatisException('PIVOT 至少需要一个分类值');
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $aggregate)) {
            throw new \Pbatis\Orm\Exception\PbatisException('非法的聚合函数名：' . $aggregate);
        }
    }
}
