<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/**
 * 条件组合：AND / OR。
 *
 * <p>对应 PyBatis 的 {@code and_()} / {@code or_()}；PHP 无法重载 {@code ==}，
 * 因此比较运算请使用 {@code $col->eq($v)} 这类显式方法。</p>
 */
class ClauseList implements SqlElement
{
    /** @var SqlElement[] */
    private array $clauses = [];

    private function __construct(private string $operator = 'AND')
    {
    }

    public static function of(SqlElement ...$clauses): self
    {
        $list = new self('AND');
        foreach ($clauses as $clause) {
            $list->clauses[] = $clause;
        }
        return $list;
    }

    /** 追加 AND 条件（返回新实例）。 */
    public function and(SqlElement ...$clauses): self
    {
        return $this->combine('AND', $clauses);
    }

    /** 追加 OR 条件（返回新实例）。 */
    public function or(SqlElement ...$clauses): self
    {
        return $this->combine('OR', $clauses);
    }

    private function combine(string $operator, array $clauses): self
    {
        $list = new self($operator);
        $list->clauses = $this->clauses;
        foreach ($clauses as $clause) {
            $list->clauses[] = $clause;
        }
        return $list;
    }

    public function getOperator(): string
    {
        return $this->operator;
    }

    /** @return SqlElement[] */
    public function getClauses(): array
    {
        return $this->clauses;
    }

    public function isEmpty(): bool
    {
        return $this->clauses === [];
    }
}
