<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/**
 * 类型接口：负责「PHP 值 ↔ 数据库」的转换与 DDL 渲染。
 *
 * <p>对应 PyBatis 的类型系统（{@code Integer} / {@code String} / {@code DateTime} …）。</p>
 */
interface Type
{
    /** 逻辑类型名（如 INTEGER）。 */
    public function getName(): string;

    /** 映射到的 PHP 类型：int / string / float / bool / array / mixed。 */
    public function getPhpType(): string;

    /** 渲染 DDL 列类型。 */
    public function getSqlType(Dialect $dialect): string;

    /** 把 PHP 值转成可绑定的规范值。 */
    public function convert(mixed $value): mixed;

    /** 把数据库返回的值转成 PHP 值。 */
    public function fetch(mixed $value): mixed;

    /** 绑定参数。 */
    public function bindValue(\PDOStatement $statement, int $index, mixed $value): void;
}
