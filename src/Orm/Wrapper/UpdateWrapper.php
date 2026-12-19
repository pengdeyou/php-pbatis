<?php

declare(strict_types=1);

namespace Pbatis\Orm\Wrapper;

use Pbatis\Sql\Literal;
use Pbatis\Sql\SqlElement;

/**
 * MyBatis-Plus 风格的更新条件构造器。
 *
 * <p>条件部分与 {@see QueryWrapper} 一致 ✓（同一套快捷方法 ✓），
 * 另外多了「设置列值」的一组方法 ✓。</p>
 *
 * <pre>
 * $w = new UpdateWrapper();
 * $w->set('status', 2)
 *   ->setIfPresent('remark', $remark)   // null 就不设 ✓
 *   ->incr('score', 1)
 *   ->eq('id', $id);
 *
 * $n = $session->update(User::class, $w->values())->where(...$w->conditions());
 * </pre>
 */
class UpdateWrapper extends QueryWrapper
{
    /** @var array<string, mixed> 设置的列值 */
    protected array $sets = [];

    /** @var array<string, string> 用原生 SQL 设置的列 */
    protected array $setSql = [];

    /** @var string[] 设置顺序（稳定 ✓） */
    protected array $setColumns = [];

    /**
     * 设置列值。
     */
    public function set(string $column, mixed $value): static
    {
        if (!array_key_exists($column, $this->sets)) {
            $this->setColumns[] = $column;
        }
        $this->sets[$column] = $value;
        return $this;
    }

    /**
     * 仅当值非 null 时设置（MP 的 setIfPresent ✓）。
     */
    public function setIfPresent(string $column, mixed $value): static
    {
        if ($value === null) {
            return $this;
        }
        return $this->set($column, $value);
    }

    /**
     * 用原生 SQL 设置列（如 {@code counter = counter + 1} ✓）。
     */
    public function setSql(string $column, string $sql): static
    {
        if (!array_key_exists($column, $this->setSql)) {
            $this->setColumns[] = $column;
        }
        $this->setSql[$column] = $sql;
        return $this;
    }

    /**
     * 列自增。
     */
    public function incr(string $column, int $step = 1): static
    {
        return $this->setSql($column, $column . ' + ' . $step);
    }

    /**
     * 列自减。
     */
    public function decr(string $column, int $step = 1): static
    {
        return $this->setSql($column, $column . ' - ' . $step);
    }

    /**
     * 返回设置的列值（普通值 ✓）。
     */
    public function values(): array
    {
        return $this->sets;
    }

    /**
     * 返回用原生 SQL 设置的列。
     */
    public function sqlValues(): array
    {
        return $this->setSql;
    }

    /**
     * 返回设置顺序（稳定 ✓）。
     */
    public function setColumns(): array
    {
        return $this->setColumns;
    }

    /**
     * 是否设置了任何列。
     */
    public function hasSet(): bool
    {
        return $this->setColumns !== [];
    }

    /**
     * 把设置转成一组「列 = 值」表达式（可直接喂给 update ✓）。
     */
    public function setExpressions(): array
    {
        $out = [];
        foreach ($this->setColumns as $column) {
            if (array_key_exists($column, $this->sets)) {
                $out[] = (new \Pbatis\Sql\ColumnRef(null, $column))->eq($this->sets[$column]);
                continue;
            }
            // 原生 SQL 设置：列 = <sql 片段>
            $out[] = new Literal($column . ' = ' . $this->setSql[$column]);
        }
        return $out;
    }
}
