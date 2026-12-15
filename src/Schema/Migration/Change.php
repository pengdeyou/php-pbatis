<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Dialect\Dialect;

/**
 * 一次结构变更。
 *
 * <p>变更既能被渲染成 SQL（供人工审查），也能被判定是否破坏性
 * （删列 / 改类型默认需要显式放行）。</p>
 */
abstract class Change
{
    /** 是否为破坏性变更（需要 allowDestructive 才允许执行）。 */
    abstract public function isDestructive(): bool;

    /**
     * 渲染成方言相关的 SQL。
     *
     * @return string[] 一个变更可能产生多条语句（如 PostgreSQL 改列要拆两条）
     */
    abstract public function toSql(Dialect $dialect): array;
}
