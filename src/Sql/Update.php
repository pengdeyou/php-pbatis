<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Schema\Table;

/** UPDATE 语句。 */
class Update implements SqlElement
{
    /** @var array<string, SqlElement> SET 子句 */
    public array $sets = [];

    public ?ClauseList $where = null;

    /**
     * 是否允许「无 WHERE 的全表操作」。
     *
     * <p>默认 false —— 编译器会阻止无 WHERE 的 UPDATE / DELETE。
     * 分片会话在**显式广播**到全部分片时会置为 true（有意的全分片操作）。</p>
     */
    public bool $allowFullTable = false;

    /** @var SqlElement[] */
    public array $returning = [];

    public function __construct(public readonly Table $table)
    {
    }

    /** 设置列值。 */
    public function values(array $values): self
    {
        foreach ($values as $column => $value) {
            $this->sets[$column] = $value instanceof SqlElement ? $value : BindParameter::of($value);
        }
        return $this;
    }

    /** 设置单列值。 */
    public function set(string $column, mixed $value): self
    {
        $this->sets[$column] = $value instanceof SqlElement ? $value : BindParameter::of($value);
        return $this;
    }

    /**
     * CASE WHEN 批量更新（一条 SQL 更新多行）。
     *
     * <pre>{@code
     * $update->setCase('status', [
     *     [$table->age->gt(60), 'retired'],
     *     [$table->age->gt(18), 'adult'],
     * ], 'minor');
     * }</pre>
     *
     * @param array $cases [条件, 值] 列表，或 ['when' => 条件, 'then' => 值] 列表
     * @param mixed $default 命中不到任何条件时的值（null 表示不写 ELSE）
     */
    /** @deprecated 用 {@see setCase()} 代替。 */
    public function set_case(mixed ...$args): self
    {
        return $this->setCase(...$args);
    }

    public function setCase(string $column, array $cases, mixed $default = null): self
    {
        $case = CaseExpression::of();
        // 目标列的类型：PostgreSQL 等库需要据此渲染 CAST(? AS type)
        $columnType = $this->table->findColumn($column)?->type;
        foreach ($cases as $item) {
            if (!is_array($item)) {
                throw new \Pbatis\Orm\Exception\PbatisException('CASE WHEN 的每一项必须是 [条件, 值] 数组');
            }
            if (array_key_exists('when', $item)) {
                $condition = $item['when'];
                $value = $item['then'] ?? null;
            } else {
                $condition = $item[0] ?? null;
                $value = $item[1] ?? null;
            }
            if (!$condition instanceof SqlElement) {
                throw new \Pbatis\Orm\Exception\PbatisException('CASE WHEN 的条件必须是 SQL 表达式');
            }
            $case = $case->when(
                $condition,
                $value instanceof SqlElement ? $value : BindParameter::of($value, $columnType)
            );
        }
        if ($default !== null) {
            $case = $case->otherwise(
                $default instanceof SqlElement ? $default : BindParameter::of($default, $columnType)
            );
        }
        $this->sets[$column] = $case;
        return $this;
    }

    /** WHERE 条件（多次调用按 AND 追加）。 */
    public function where(SqlElement ...$conditions): self
    {
        foreach ($conditions as $condition) {
            $this->where = $this->where === null ? ClauseList::of($condition) : $this->where->and($condition);
        }
        return $this;
    }

    public function returning(SqlElement ...$expressions): self
    {
        foreach ($expressions as $expression) {
            $this->returning[] = $expression;
        }
        return $this;
    }
}
