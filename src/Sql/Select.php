<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Schema\Table;

/**
 * SELECT 语句。
 *
 * <p>用法与 PyBatis 一致：{@code select(users)->where(...)->orderBy(...)->limit(...)}。</p>
 */
class Select implements SqlElement
{
    /** @var SqlElement[] */
    public array $columns = [];

    /** @var FromClause[] */
    public array $froms = [];

    /** @var JoinClause[] */
    public array $joins = [];

    public ?ClauseList $where = null;

    /** @var SqlElement[] */
    public array $groupBy = [];

    public ?ClauseList $having = null;

    /** @var OrderByElement[] */
    public array $orderBy = [];

    public ?int $limit = null;
    public ?int $offset = null;
    public bool $distinct = false;
    public bool $forUpdate = false;

    /** @var array<int, array{name: string, query: Select, recursive: bool}> */
    public array $ctes = [];

    /** @var array<int, array{op: string, select: Select}> */
    public array $unionOps = [];

    /** @var SqlElement[] */
    public array $returning = [];

    /** 数据透视配置。 */
    public ?Pivot $pivot = null;

    /** 反透视配置。 */
    public ?Unpivot $unpivot = null;

    public function __construct(SqlElement|Table ...$columns)
    {
        foreach ($columns as $column) {
            $this->select($column);
        }
    }

    /**
     * 选择列。
     *
     * <p>传入 {@see Table} 表示「选择该表的全部列」，并自动补上 FROM（对应 PyBatis 的
     * {@code select(users)}）。</p>
     */
    public function select(SqlElement|Table ...$columns): self
    {
        foreach ($columns as $column) {
            if ($column instanceof Table) {
                foreach ($column->getColumnNames() as $name) {
                    $this->columns[] = new ColumnRef($column, $name);
                }
                $this->froms[] = FromClause::of($column);
                continue;
            }
            $this->columns[] = $column;
        }
        return $this;
    }

    /**
     * FROM 表。
     *
     * <p>同一个来源重复添加会被忽略：{@code select($users)->selectFrom($users)}
     * 只产生一个 {@code FROM users}，不会退化成自连接。</p>
     */
    /** @deprecated 用 {@see selectFrom()} 代替。 */
    public function select_from(mixed ...$args): self
    {
        return $this->selectFrom(...$args);
    }

    public function selectFrom(Table|Select $source, ?string $alias = null): self
    {
        foreach ($this->froms as $from) {
            if ($from->source === $source && $from->alias === $alias) {
                return $this;
            }
        }
        $this->froms[] = FromClause::of($source, $alias);
        return $this;
    }

    /** WHERE 条件（多次调用按 AND 追加）。 */
    public function where(SqlElement ...$conditions): self
    {
        foreach ($conditions as $condition) {
            if ($condition instanceof ClauseList) {
                $this->where = $this->where === null ? $condition : $this->where->and($condition);
            } else {
                $this->where = $this->where === null
                    ? ClauseList::of($condition)
                    : $this->where->and($condition);
            }
        }
        return $this;
    }

    /** ORDER BY。 */
    /** @deprecated 用 {@see orderBy()} 代替。 */
    public function order_by(mixed ...$args): self
    {
        return $this->orderBy(...$args);
    }

    public function orderBy(OrderByElement|SqlElement ...$expressions): self
    {
        foreach ($expressions as $expression) {
            $this->orderBy[] = $expression instanceof OrderByElement
                ? $expression
                : new OrderByElement($expression, true);
        }
        return $this;
    }

    /** GROUP BY。 */
    /** @deprecated 用 {@see groupBy()} 代替。 */
    public function group_by(mixed ...$args): self
    {
        return $this->groupBy(...$args);
    }

    public function groupBy(SqlElement ...$expressions): self
    {
        foreach ($expressions as $expression) {
            $this->groupBy[] = $expression;
        }
        return $this;
    }

    /** HAVING 条件。 */
    public function having(SqlElement ...$conditions): self
    {
        foreach ($conditions as $condition) {
            $this->having = $this->having === null ? ClauseList::of($condition) : $this->having->and($condition);
        }
        return $this;
    }

    /**
     * LIMIT / OFFSET。
     *
     * <p>{@code limit(10)} 只设条数；{@code limit(10, 20)} 等价于
     * {@code limit(10)->offset(20)}（每页 10 条、跳过前 20 条）。</p>
     */
    public function limit(int $limit, int $offset = 0): self
    {
        $this->limit = $limit;
        if ($offset > 0) {
            $this->offset = $offset;
        }
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    public function distinct(bool $distinct = true): self
    {
        $this->distinct = $distinct;
        return $this;
    }

    /** INNER JOIN。 */
    public function join(Table|Select $target, ?SqlElement $on = null, ?string $alias = null): self
    {
        $this->joins[] = new JoinClause($target, $on, JoinClause::INNER, $alias);
        return $this;
    }

    /** LEFT OUTER JOIN。 */
    /**
     * LEFT OUTER JOIN。
     *
     * <p>左表行在右表匹配不上时保留，右表列补 NULL。</p>
     */
    public function leftJoin(Table|Select $target, ?SqlElement $on = null, ?string $alias = null): self
    {
        $this->joins[] = new JoinClause($target, $on, JoinClause::LEFT, $alias);
        return $this;
    }

    /** @deprecated 用 {@see leftJoin()} 代替（LEFT OUTER JOIN 的别名）。 */
    public function outerJoin(mixed ...$args): self
    {
        return $this->leftJoin(...$args);
    }

    /** 指定类型的 JOIN。 */
    /** @deprecated 用 {@see joinAs()} 代替。 */
    public function join_as(mixed ...$args): self
    {
        return $this->joinAs(...$args);
    }

    public function joinAs(string $type, Table|Select $target, ?SqlElement $on = null, ?string $alias = null): self
    {
        $this->joins[] = new JoinClause($target, $on, $type, $alias);
        return $this;
    }

    /** CTE（公共表表达式）。 */
    public function cte(string $name, Select $query): self
    {
        $this->ctes[] = ['name' => $name, 'query' => $query, 'recursive' => false];
        return $this;
    }

    /**
     * 递归 CTE（{@code WITH RECURSIVE}）。
     *
     * <pre>{@code
     * $tree = (new Select())->selectFrom($employees)->where($employees->parent_id->isNull());
     * $recursive = (new Select())->selectFrom($employees)
     *     ->join($treeRef, $employees->parent_id->eq($treeRef->id));
     * $select->cteRecursive('emp_tree', $tree->unionAll($recursive));
     * }</pre>
     */
    /** @deprecated 用 {@see cteRecursive()} 代替。 */
    public function cte_recursive(mixed ...$args): self
    {
        return $this->cteRecursive(...$args);
    }

    public function cteRecursive(string $name, Select $query): self
    {
        $this->ctes[] = ['name' => $name, 'query' => $query, 'recursive' => true];
        return $this;
    }

    /**
     * 数据透视（PIVOT）。
     *
     * <p>渲染成可移植的 {@code AGG(CASE WHEN 透视列 = ? THEN 值列 END) AS 分类} 追加到选择列表；
     * 透视列缺省取第一个 GROUP BY 列。</p>
     */
    public function pivot(
        SqlElement $valueColumn,
        array $categories,
        string $aggregate = 'SUM',
        ?SqlElement $pivotColumn = null,
    ): self {
        $this->pivot = new Pivot($valueColumn, $categories, $aggregate, $pivotColumn);
        return $this;
    }

    /**
     * 反透视（UNPIVOT）。
     *
     * <p>渲染成 {@code UNION ALL}：每支 = 保留列 + 名称常量列 + 一个待展开列。</p>
     */
    public function unpivot(
        array $keepColumns,
        array $valueColumns,
        string $nameColumn = 'name',
        string $valueColumn = 'value',
    ): self {
        $this->unpivot = new Unpivot($keepColumns, $valueColumns, $nameColumn, $valueColumn);
        return $this;
    }

    public function union(Select $other): self
    {
        $this->unionOps[] = ['op' => 'UNION', 'select' => $other];
        return $this;
    }

    /** @deprecated 用 {@see unionAll()} 代替。 */
    public function union_all(mixed ...$args): self
    {
        return $this->unionAll(...$args);
    }

    public function unionAll(Select $other): self
    {
        $this->unionOps[] = ['op' => 'UNION ALL', 'select' => $other];
        return $this;
    }

    public function intersect(Select $other): self
    {
        $this->unionOps[] = ['op' => 'INTERSECT', 'select' => $other];
        return $this;
    }

    public function except(Select $other): self
    {
        $this->unionOps[] = ['op' => 'EXCEPT', 'select' => $other];
        return $this;
    }

    /** RETURNING 子句。 */
    public function returning(SqlElement ...$expressions): self
    {
        foreach ($expressions as $expression) {
            $this->returning[] = $expression;
        }
        return $this;
    }

    /** 行级锁：{@code SELECT ... FOR UPDATE}。 */
    /** @deprecated 用 {@see withForUpdate()} 代替。 */
    public function with_for_update(mixed ...$args): self
    {
        return $this->withForUpdate(...$args);
    }

    public function withForUpdate(): self
    {
        $this->forUpdate = true;
        return $this;
    }
}
