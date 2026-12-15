<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/**
 * 反透视（UNPIVOT）定义。
 *
 * <p>渲染成可移植的 {@code UNION ALL}：每个待展开列生成一支
 * {@code 保留列, '列名' AS 名称列, 待展开列 AS 值列}。</p>
 *
 * <p>待展开列类型必须一致，否则 UNION ALL 的列类型无法合并。</p>
 */
class Unpivot implements SqlElement
{
    /**
     * @param SqlElement[] $keepColumns 保留列
     * @param SqlElement[] $valueColumns 待展开列
     * @param string $nameColumn 名称常量列名
     * @param string $valueColumn 值列名
     */
    public function __construct(
        public readonly array $keepColumns,
        public readonly array $valueColumns,
        public readonly string $nameColumn = 'name',
        public readonly string $valueColumn = 'value',
    ) {
        if ($valueColumns === []) {
            throw new \Pbatis\Orm\Exception\PbatisException('UNPIVOT 至少需要一个待展开列');
        }
    }
}
