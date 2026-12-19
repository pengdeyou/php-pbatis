<?php

declare(strict_types=1);

namespace Pbatis\Orm\Wrapper;

use Pbatis\Sql\ClauseList;
use Pbatis\Sql\ColumnRef;
use Pbatis\Sql\Literal;
use Pbatis\Sql\OrderByElement;
use Pbatis\Sql\Select;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\UnaryExpression;

/**
 * MyBatis-Plus 风格的查询条件构造器。
 *
 * <p>各语言的快捷方法名字与语义保持一致 ✓（规范见 gbatis 仓库的 WRAPPER.md ✓），
 * 换语言时不用重新学一遍 ✓。</p>
 *
 * <p>PHP 没有方法引用 ✓ 所以列名用字符串 ✓（对应 MP 的 Lambda 风格 ✓
 * 在 Java 里是 {@code User::getName} ✓ 在 PHP 里是 {@code 'name'} ✓）。</p>
 *
 * <pre>
 * $w = new QueryWrapper();
 * $w->eq('status', 1)
 *   ->like('name', '张%')
 *   ->in('id', [1, 2, 3])
 *   ->orderByAsc('created_at');
 *
 * $users = $session->select(User::class)->where(...$w->conditions())->all();
 * </pre>
 */
class QueryWrapper
{
    /** @var SqlElement[] AND 条件 */
    protected array $conditions = [];

    /** @var SqlElement[][] OR 分组：组内 AND，组之间 OR（MP 的 or() 语义 ✓） */
    protected array $orGroups = [];

    /** @var string[] 查询列 */
    protected array $selects = [];

    /** @var string[] 排序片段 */
    protected array $orderBy = [];

    /** @var string[] 分组列 */
    protected array $groupBy = [];

    /** @var SqlElement[] 分组后过滤 */
    protected array $having = [];

    /** @var string 追加到 SQL 末尾的片段 */
    protected string $lastSql = '';

    /** @var int|null 限制条数 */
    protected ?int $limit = null;

    /** @var int|null 偏移 */
    protected ?int $offset = null;

    // ---------- 条件（方法名与 MyBatis-Plus 一致 ✓） ----------

    /** 等于。 */
    public function eq(string $column, mixed $value): static
    {
        return $this->add((new ColumnRef(null, $column))->eq($value));
    }

    /** 不等于。 */
    public function ne(string $column, mixed $value): static
    {
        return $this->add((new ColumnRef(null, $column))->ne($value));
    }

    /** 大于。 */
    public function gt(string $column, mixed $value): static
    {
        return $this->add((new ColumnRef(null, $column))->gt($value));
    }

    /** 大于等于。 */
    public function ge(string $column, mixed $value): static
    {
        return $this->add((new ColumnRef(null, $column))->ge($value));
    }

    /** 小于。 */
    public function lt(string $column, mixed $value): static
    {
        return $this->add((new ColumnRef(null, $column))->lt($value));
    }

    /** 小于等于。 */
    public function le(string $column, mixed $value): static
    {
        return $this->add((new ColumnRef(null, $column))->le($value));
    }

    /** 模糊匹配（模式里自带 % ✓ —— MP 的 like 不自动加 % ✓）。 */
    public function like(string $column, string $pattern): static
    {
        return $this->add((new ColumnRef(null, $column))->like($pattern));
    }

    /** 左模糊（自动在左边加 % ✓）。 */
    public function likeLeft(string $column, string $pattern): static
    {
        return $this->add((new ColumnRef(null, $column))->like('%' . $pattern));
    }

    /** 右模糊（自动在右边加 % ✓）。 */
    public function likeRight(string $column, string $pattern): static
    {
        return $this->add((new ColumnRef(null, $column))->like($pattern . '%'));
    }

    /** 不模糊匹配。 */
    public function notLike(string $column, string $pattern): static
    {
        return $this->add((new ColumnRef(null, $column))->notLike($pattern));
    }

    /** 在集合内。 */
    public function in(string $column, array $values): static
    {
        return $this->add((new ColumnRef(null, $column))->in($values));
    }

    /** 不在集合内。 */
    public function notIn(string $column, array $values): static
    {
        return $this->add((new ColumnRef(null, $column))->notIn($values));
    }

    /** 在区间内（含边界 ✓）。 */
    public function between(string $column, mixed $low, mixed $high): static
    {
        return $this->add((new ColumnRef(null, $column))->between($low, $high));
    }

    /** 不在区间内。 */
    public function notBetween(string $column, mixed $low, mixed $high): static
    {
        $between = (new ColumnRef(null, $column))->between($low, $high);
        return $this->add(UnaryExpression::not($between));
    }

    /** 为空。 */
    public function isNull(string $column): static
    {
        return $this->add((new ColumnRef(null, $column))->isNull());
    }

    /** 不为空。 */
    public function isNotNull(string $column): static
    {
        return $this->add((new ColumnRef(null, $column))->isNotNull());
    }

    /**
     * 追加原生 SQL 条件（MP 的 apply ✓）。
     *
     * <p>原样进 SQL ✓ **不做参数绑定** ✓ —— 传进来的字符串必须可信 ✓
     * （拼字符串有注入风险 ✗ 常规条件请用 eq/in 这类带绑定的写法 ✓）。</p>
     */
    public function apply(string $sql): static
    {
        return $this->add(new Literal($sql));
    }

    /** 把一批条件用 AND 追加。 */
    public function and(SqlElement ...$conditions): static
    {
        foreach ($conditions as $condition) {
            $this->add($condition);
        }
        return $this;
    }

    /**
     * 把一批条件用 OR 追加。
     *
     * <p>语义：这一组与**前面所有条件**用 OR 连起来 ✓（与 MP 一致 ✓）。</p>
     */
    public function or(SqlElement ...$conditions): static
    {
        if ($conditions === []) {
            return $this;
        }
        $this->orGroups[] = $conditions;
        return $this;
    }

    /** 取反。 */
    public function not(SqlElement $condition): static
    {
        return $this->add(UnaryExpression::not($condition));
    }

    // ---------- 投影与排序 ----------

    /** 指定查询列。 */
    public function select(string ...$columns): static
    {
        foreach ($columns as $column) {
            $this->selects[] = $column;
        }
        return $this;
    }

    /** 升序排序。 */
    public function orderByAsc(string ...$columns): static
    {
        foreach ($columns as $column) {
            $this->orderBy[] = $column . ' ASC';
        }
        return $this;
    }

    /** 降序排序。 */
    public function orderByDesc(string ...$columns): static
    {
        foreach ($columns as $column) {
            $this->orderBy[] = $column . ' DESC';
        }
        return $this;
    }

    /** 分组。 */
    public function groupBy(string ...$columns): static
    {
        foreach ($columns as $column) {
            $this->groupBy[] = $column;
        }
        return $this;
    }

    /** 分组后过滤。 */
    public function having(SqlElement ...$conditions): static
    {
        foreach ($conditions as $condition) {
            $this->having[] = $condition;
        }
        return $this;
    }

    /** 限制条数。 */
    public function limit(int $limit): static
    {
        $this->limit = $limit;
        return $this;
    }

    /** 偏移。 */
    public function offset(int $offset): static
    {
        $this->offset = $offset;
        return $this;
    }

    /** 分页（页码从 1 开始 ✓）。 */
    public function page(int $page, int $size): static
    {
        $this->offset = max(0, ($page - 1) * $size);
        $this->limit = $size;
        return $this;
    }

    /** 追加到 SQL 末尾的片段（如 {@code LIMIT 1} ✓）。 */
    public function last(string $sql): static
    {
        $this->lastSql = $sql;
        return $this;
    }

    // ---------- 输出 ----------

    /**
     * 返回条件表达式列表（可直接喂给 {@code where(...)} ✓）。
     *
     * <p>OR 分组会被包成一个 {@code (... OR ...)} 表达式 ✓ 追加在最后 ✓
     * —— 语义是「前面的条件 OR 这一组」✓ 与 MP 一致 ✓。</p>
     */
    public function conditions(): array
    {
        $out = $this->conditions;
        foreach ($this->orGroups as $group) {
            $out[] = count($group) === 1
                ? $group[0]
                : ClauseList::of(...$group)->or();
        }
        return $out;
    }

    /** AND 条件（不含 OR 分组 ✓）。 */
    public function andConditions(): array
    {
        return $this->conditions;
    }

    /** 查询列。 */
    public function selects(): array
    {
        return $this->selects;
    }

    /** 排序片段。 */
    public function orderBy(): array
    {
        return $this->orderBy;
    }

    /** 分组列。 */
    public function groupByColumns(): array
    {
        return $this->groupBy;
    }

    /** 分组后过滤条件。 */
    public function havingConditions(): array
    {
        return $this->having;
    }

    /** 末尾 SQL 片段。 */
    public function lastSql(): string
    {
        return $this->lastSql;
    }

    /** 限制条数。 */
    public function limitValue(): ?int
    {
        return $this->limit;
    }

    /** 偏移。 */
    public function offsetValue(): ?int
    {
        return $this->offset;
    }

    /** 是否没有任何条件。 */
    public function isEmpty(): bool
    {
        return $this->conditions === [] && $this->orGroups === [];
    }

    /**
     * 把条件套到一个 Select 上（省掉手工 where ✓）。
     */
    public function applyTo(Select $select): Select
    {
        foreach ($this->selects as $column) {
            $select = $select->select(new ColumnRef(null, $column));
        }
        foreach ($this->conditions() as $condition) {
            $select = $select->where($condition);
        }
        foreach ($this->groupBy as $column) {
            $select = $select->groupBy(new ColumnRef(null, $column));
        }
        foreach ($this->having as $condition) {
            $select = $select->having($condition);
        }
        foreach ($this->orderBy as $fragment) {
            [$column, $direction] = array_pad(explode(' ', $fragment, 2), 2, 'ASC');
            $select = $select->orderBy(
                new OrderByElement(new ColumnRef(null, $column), strtoupper($direction) === 'DESC'),
            );
        }
        if ($this->limit !== null) {
            $select = $select->limit($this->limit);
        }
        if ($this->offset !== null) {
            $select = $select->offset($this->offset);
        }
        return $select;
    }

    /** 追加一个 AND 条件。 */
    protected function add(SqlElement $condition): static
    {
        $this->conditions[] = $condition;
        return $this;
    }
}
