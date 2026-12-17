<?php

declare(strict_types=1);

namespace Pbatis\Sql\Compiler;

use Pbatis\Dialect\Dialect;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Sql\BinaryExpression;
use Pbatis\Sql\BetweenExpression;
use Pbatis\Sql\BindParameter;
use Pbatis\Sql\CaseExpression;
use Pbatis\Sql\ClauseList;
use Pbatis\Sql\ColumnRef;
use Pbatis\Sql\CompiledStatement;
use Pbatis\Sql\Delete;
use Pbatis\Sql\FromClause;
use Pbatis\Sql\FunctionCall;
use Pbatis\Sql\Insert;
use Pbatis\Sql\JoinClause;
use Pbatis\Sql\Literal;
use Pbatis\Sql\OrderByElement;
use Pbatis\Sql\ProcedureCall;
use Pbatis\Sql\ProcedureParam;
use Pbatis\Sql\Select;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\UnaryExpression;
use Pbatis\Sql\Update;
use Pbatis\Sql\ValueList;
use Pbatis\Sql\Window;
use Pbatis\Types\BooleanType;
use Pbatis\Types\DateTimeType;
use Pbatis\Types\DoubleType;
use Pbatis\Types\IntegerType;
use Pbatis\Types\TextType;
use Pbatis\Types\Type;

/**
 * SQL 编译器：把表达式树编译成方言相关的 SQL 文本 + 绑定参数。
 *
 * <p>参数顺序严格按出现顺序（外层 WHERE → 子查询 WHERE），子查询共享同一参数列表。</p>
 */
class SqlCompiler
{
    /** @var BindParameter[] */
    private array $params = [];

    public function __construct(private Dialect $dialect)
    {
    }

    public function getDialect(): Dialect
    {
        return $this->dialect;
    }

    /** 编译任意语句。 */
    public function compile(SqlElement $statement): CompiledStatement
    {
        $this->params = [];
        $sql = $this->compile_statement($statement);
        return new CompiledStatement($sql, $this->params);
    }

    private function compile_statement(SqlElement $statement): string
    {
        return match (true) {
            $statement instanceof Literal => $statement->text,
            $statement instanceof Select => $this->compile_select($statement),
            $statement instanceof Insert => $this->compile_insert($statement),
            $statement instanceof Update => $this->compile_update($statement),
            $statement instanceof Delete => $this->compile_delete($statement),
            $statement instanceof ProcedureCall => $this->compile_procedure_call($statement),
            default => throw new PbatisException('不支持的语句类型：' . $statement::class),
        };
    }

    // ---------- SELECT ----------

    private function compile_select(Select $select): string
    {
        $parts = [];
        if ($select->ctes !== []) {
            $ctes = [];
            $recursive = false;
            foreach ($select->ctes as $cte) {
                $recursive = $recursive || ($cte['recursive'] ?? false);
                $ctes[] = $this->dialect->quoteIdentifier($cte['name'])
                    . ' AS (' . $this->compile_select_chain($cte['query']) . ')';
            }
            $parts[] = ($recursive ? 'WITH RECURSIVE ' : 'WITH ') . implode(', ', $ctes);
        }
        $parts[] = $this->compile_select_chain($select);
        return implode(' ', $parts);
    }

    /** SELECT 语句体 + UNION 链（子查询 / CTE 体都走这里，保证 UNION 不丢失）。 */
    private function compile_select_chain(Select $select): string
    {
        $sql = $this->compile_select_body($select);
        foreach ($select->unionOps as $union) {
            $sql .= ' ' . $union['op'] . ' ' . $this->compile_select_chain($union['select']);
        }
        return $sql;
    }

    private function compile_select_body(Select $select): string
    {
        if ($select->unpivot !== null) {
            return $this->compile_unpivot($select);
        }
        $sql = 'SELECT ';
        if ($select->distinct) {
            $sql .= 'DISTINCT ';
        }
        $columns = $select->columns;
        if ($select->pivot !== null) {
            foreach ($this->pivot_columns($select) as $column) {
                $columns[] = $column;
            }
        }
        if ($columns === []) {
            $sql .= '*';
        } else {
            $sql .= implode(', ', array_map(fn (SqlElement $c) => $this->compile_element($c), $columns));
        }
        $sql .= $this->compile_from_part($select);
        $sql .= $this->compile_order_limit($select);
        if ($select->forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        return $sql;
    }

    /** FROM / JOIN / WHERE / GROUP BY / HAVING。 */
    private function compile_from_part(Select $select): string
    {
        $sql = '';
        if ($select->froms !== []) {
            $sql .= ' FROM ' . implode(', ', array_map(
                fn (FromClause $f) => $this->compile_from($f),
                $select->froms
            ));
        } else {
            // 没写 select_from 时，从选择列推断唯一来源表：
            // select($users->name) → SELECT "users"."name" FROM "users"
            $inferred = $this->infer_from($select);
            if ($inferred !== null) {
                $sql .= ' FROM ' . $this->compile_from($inferred);
            }
        }
        foreach ($select->joins as $join) {
            $sql .= ' ' . $this->compile_join($join);
        }
        if ($select->where !== null && !$select->where->isEmpty()) {
            $sql .= ' WHERE ' . $this->compile_clause_list($select->where);
        }
        if ($select->groupBy !== []) {
            $sql .= ' GROUP BY ' . implode(', ', array_map(
                fn (SqlElement $e) => $this->compile_element($e),
                $select->groupBy
            ));
        }
        if ($select->having !== null && !$select->having->isEmpty()) {
            $sql .= ' HAVING ' . $this->compile_clause_list($select->having);
        }
        return $sql;
    }

    /**
     * 从选择列推断 FROM。
     *
     * <p>所有列都属于同一张表时自动补 FROM；跨表（多来源）无法推断，返回 null，
     * 由调用方显式 {@code select_from()}。</p>
     */
    private function infer_from(Select $select): ?FromClause
    {
        $table = null;
        foreach ($select->columns as $column) {
            if (!$column instanceof ColumnRef) {
                continue; // 函数 / 字面量等不参与推断
            }
            $owner = $column->getTable();
            if ($owner === null) {
                continue;
            }
            if ($table === null) {
                $table = $owner;
            } elseif ($table !== $owner) {
                return null;
            }
        }
        return $table === null ? null : FromClause::of($table);
    }

    /** ORDER BY + LIMIT。 */
    private function compile_order_limit(Select $select): string
    {
        $sql = '';
        if ($select->orderBy !== []) {
            $items = [];
            foreach ($select->orderBy as $order) {
                $items[] = $this->compile_element($order->expression)
                    . ($order->ascending ? '' : ' DESC');
            }
            $sql .= ' ORDER BY ' . implode(', ', $items);
        }
        $sql .= $this->dialect->getLimitClause($select->limit, $select->offset);
        return $sql;
    }

    /**
     * PIVOT 展开成聚合列。
     *
     * @return SqlElement[]
     */
    private function pivot_columns(Select $select): array
    {
        $pivot = $select->pivot;
        if ($pivot === null) {
            return [];
        }
        $pivotColumn = $pivot->pivotColumn;
        if ($pivotColumn === null) {
            $pivotColumn = $select->groupBy[0] ?? null;
        }
        if ($pivotColumn === null) {
            throw new PbatisException('PIVOT 需要指定透视列或至少一个 GROUP BY 列');
        }
        $columns = [];
        foreach ($pivot->categories as $category) {
            $case = CaseExpression::of()->when($pivotColumn->eq($category), $pivot->valueColumn);
            $function = new FunctionCall(strtoupper($pivot->aggregate), [$case]);
            $columns[] = $function->label((string) $category);
        }
        return $columns;
    }

    /** UNPIVOT 展开成 UNION ALL。 */
    private function compile_unpivot(Select $select): string
    {
        $unpivot = $select->unpivot;
        if ($unpivot === null) {
            return $this->compile_select_body($select);
        }
        $keep = [];
        foreach ($unpivot->keepColumns as $column) {
            $keep[] = $this->compile_element($column);
        }
        $keepSql = $keep === [] ? '*' : implode(', ', $keep);
        $branches = [];
        foreach ($unpivot->valueColumns as $column) {
            $name = $this->element_name($column);
            $branch = 'SELECT ' . $keepSql
                . ', ' . $this->quote_string_literal($name)
                . ' AS ' . $this->dialect->quoteIdentifier($unpivot->nameColumn)
                . ', ' . $this->compile_element($column)
                . ' AS ' . $this->dialect->quoteIdentifier($unpivot->valueColumn);
            $branch .= $this->compile_from_part($select);
            $branches[] = $branch;
        }
        $sql = implode(' UNION ALL ', $branches);
        $sql .= $this->compile_order_limit($select);
        return $sql;
    }

    /** 元素的显示名（用于 UNPIVOT 的名称常量列）。 */
    private function element_name(SqlElement $element): string
    {
        if ($element instanceof ColumnRef) {
            return $element->getLabel() ?? $element->getName();
        }
        throw new PbatisException('UNPIVOT 的待展开列必须是列引用');
    }

    /** 字符串字面量（按方言转义）。 */
    private function quote_string_literal(string $value): string
    {
        if ($this->dialect->getName() === 'mysql') {
            return "'" . str_replace(['\\', "'"], ['\\\\', "''"], $value) . "'";
        }
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function compile_from(FromClause $from): string
    {
        if ($from->source instanceof Select) {
            return '(' . $this->compile_select_chain($from->source) . ')'
                . ($from->alias !== null ? ' ' . $this->dialect->quoteIdentifier($from->alias) : '');
        }
        $table = $from->source;
        $name = $this->dialect->quoteIdentifier($table->getName());
        if ($from->alias !== null) {
            $name .= ' ' . $this->dialect->quoteIdentifier($from->alias);
        }
        return $name;
    }

    private function compile_join(JoinClause $join): string
    {
        $sql = $join->type . ' JOIN ' . $this->compile_from(FromClause::of($join->target, $join->alias));
        if ($join->on !== null) {
            $sql .= ' ON ' . $this->compile_element($join->on);
        }
        return $sql;
    }

    // ---------- INSERT ----------

    private function compile_insert(Insert $insert): string
    {
        $sql = 'INSERT INTO ' . $this->dialect->quoteIdentifier($insert->table->getName());
        $columns = array_keys($insert->rows[0] ?? []);
        if ($insert->columns !== []) {
            $columns = $insert->columns;
        }
        if ($columns !== []) {
            $sql .= ' (' . implode(', ', array_map(
                fn (string $c) => $this->dialect->quoteIdentifier($c),
                $columns
            )) . ')';
        }
        if ($insert->selectFrom !== null) {
            $sql .= ' ' . $this->compile_select_body($insert->selectFrom);
        } else {
            $rows = [];
            foreach ($insert->rows as $row) {
                $cells = [];
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    if ($value instanceof SqlElement) {
                        $cells[] = $this->compile_element($value);
                    } else {
                        $cells[] = $this->compile_element(BindParameter::of($value, $this->column_type($column)));
                    }
                }
                $rows[] = '(' . implode(', ', $cells) . ')';
            }
            $sql .= ' VALUES ' . implode(', ', $rows);
        }
        if ($insert->conflictColumns !== []) {
            $sql .= $this->compile_upsert_suffix($insert);
        } elseif ($insert->updateColumns !== []) {
            $sql .= $this->compile_upsert_suffix($insert);
        }
        if ($insert->returning !== [] && $this->dialect->supportsReturning()) {
            $sql .= ' RETURNING ' . implode(', ', array_map(
                fn (SqlElement $e) => $this->compile_element($e),
                $insert->returning
            ));
        }
        return $sql;
    }

    private function compile_upsert_suffix(Insert $insert): string
    {
        $table = $this->dialect->quoteIdentifier($insert->table->getName());
        $updateColumns = $insert->updateColumns;
        if ($updateColumns === []) {
            $updateColumns = array_values(array_diff(
                array_keys($insert->rows[0] ?? []),
                $insert->conflictColumns
            ));
        }
        if (!$this->dialect->supportsUpsert()) {
            throw new PbatisException('当前方言不支持 UPSERT：' . $this->dialect->getName());
        }
        if ($this->dialect->getName() === 'mysql') {
            $sets = [];
            foreach ($updateColumns as $column) {
                $sets[] = $this->dialect->quoteIdentifier($column)
                    . ' = VALUES(' . $this->dialect->quoteIdentifier($column) . ')';
            }
            return ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
        }
        $conflict = implode(', ', array_map(
            fn (string $c) => $this->dialect->quoteIdentifier($c),
            $insert->conflictColumns
        ));
        $sets = [];
        foreach ($updateColumns as $column) {
            $sets[] = $this->dialect->quoteIdentifier($column) . ' = EXCLUDED.'
                . $this->dialect->quoteIdentifier($column);
        }
        $suffix = ' ON CONFLICT (' . $conflict . ') DO UPDATE SET ' . implode(', ', $sets);
        if ($this->dialect->getName() === 'sqlite') {
            $suffix = ' ON CONFLICT (' . $conflict . ') DO UPDATE SET ' . implode(', ', $sets);
        }
        return $suffix;
    }

    // ---------- UPDATE / DELETE ----------

    private function compile_update(Update $update): string
    {
        if ($update->sets === []) {
            throw new PbatisException('UPDATE 至少需要一个 SET 子句');
        }
        if (!$update->allowFullTable) {
            $this->require_dml_guard($update->where, 'UPDATE', $update->table->getName());
        }
        $sql = 'UPDATE ' . $this->dialect->quoteIdentifier($update->table->getName()) . ' SET ';
        $sets = [];
        foreach ($update->sets as $column => $value) {
            $sets[] = $this->dialect->quoteIdentifier((string) $column) . ' = '
                . $this->compile_element($value);
        }
        $sql .= implode(', ', $sets);
        if ($update->where !== null && !$update->where->isEmpty()) {
            $sql .= ' WHERE ' . $this->compile_clause_list($update->where);
        }
        if ($update->returning !== [] && $this->dialect->supportsReturning()) {
            $sql .= ' RETURNING ' . implode(', ', array_map(
                fn (SqlElement $e) => $this->compile_element($e),
                $update->returning
            ));
        }
        return $sql;
    }

    private function compile_delete(Delete $delete): string
    {
        if (!$delete->allowFullTable) {
            $this->require_dml_guard($delete->where, 'DELETE', $delete->table->getName());
        }
        $sql = 'DELETE FROM ' . $this->dialect->quoteIdentifier($delete->table->getName());
        if ($delete->where !== null && !$delete->where->isEmpty()) {
            $sql .= ' WHERE ' . $this->compile_clause_list($delete->where);
        }
        if ($delete->returning !== [] && $this->dialect->supportsReturning()) {
            $sql .= ' RETURNING ' . implode(', ', array_map(
                fn (SqlElement $e) => $this->compile_element($e),
                $delete->returning
            ));
        }
        return $sql;
    }

    /** DML 安全护栏：无 WHERE 的 UPDATE / DELETE 直接报错。 */
    private function require_dml_guard(?ClauseList $where, string $operation, string $table): void
    {
        if ($where === null || $where->isEmpty()) {
            throw new PbatisException(
                $operation . ' ' . $table . ' 缺少 WHERE 条件，已阻止全表操作');
        }
    }

    // ---------- 表达式 ----------

    private function compile_element(SqlElement $element): string
    {
        return match (true) {
            $element instanceof ColumnRef => $this->compile_column_ref($element),
            $element instanceof BindParameter => $this->compile_bind($element),
            $element instanceof Literal => $this->compile_literal($element),
            $element instanceof BinaryExpression => $this->compile_binary($element),
            $element instanceof BetweenExpression => $this->compile_between($element),
            $element instanceof UnaryExpression => $element->postfix
                ? $this->compile_element($element->operand) . ' ' . $element->operator
                : $element->operator . ' ' . $this->compile_element($element->operand),
            $element instanceof ClauseList => $this->compile_clause_list($element),
            $element instanceof ValueList => $this->compile_value_list($element),
            $element instanceof FunctionCall => $this->compile_function($element),
            $element instanceof CaseExpression => $this->compile_case($element),
            $element instanceof Select => '(' . $this->compile_select_chain($element) . ')',
            default => throw new PbatisException('不支持的表达式类型：' . $element::class),
        };
    }

    private function compile_literal(Literal $literal): string
    {
        $sql = $literal->text;
        if ($literal->getLabel() !== null) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($literal->getLabel());
        }
        return $sql;
    }

    private function compile_column_ref(ColumnRef $ref): string
    {
        $name = $ref->getName();
        // COUNT(*) 等聚合里的星号是通配符，不能被当成列名加引号
        $sql = $name === '*' ? '*' : $this->dialect->quoteIdentifier($name);
        $table = $ref->getTable();
        if ($table !== null) {
            $prefix = $table->getAlias() ?? $table->getName();
            $sql = $this->dialect->quoteIdentifier($prefix) . '.' . $sql;
        }
        if ($ref->getLabel() !== null) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($ref->getLabel());
        }
        return $sql;
    }

    private function compile_bind(BindParameter $param): string
    {
        $this->params[] = $param;
        return '?';
    }

    private function compile_binary(BinaryExpression $binary): string
    {
        $sql = $this->compile_element($binary->left)
            . ' ' . $binary->operator . ' '
            . $this->compile_element($binary->right);
        if ($binary->negate) {
            $sql = 'NOT (' . $sql . ')';
        }
        if ($binary->getLabel() !== null) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($binary->getLabel());
        }
        return $sql;
    }

    private function compile_between(BetweenExpression $between): string
    {
        $sql = $this->compile_element($between->operand)
            . ($between->negate ? ' NOT BETWEEN ' : ' BETWEEN ')
            . $this->compile_element($between->getLow())
            . ' AND ' . $this->compile_element($between->getHigh());
        return $sql;
    }

    private function compile_clause_list(ClauseList $list): string
    {
        if ($list->isEmpty()) {
            return '';
        }
        $parts = [];
        foreach ($list->getClauses() as $clause) {
            $parts[] = $this->compile_element($clause);
        }
        return '(' . implode(' ' . $list->getOperator() . ' ', $parts) . ')';
    }

    private function compile_value_list(ValueList $list): string
    {
        $parts = [];
        foreach ($list->getValues() as $value) {
            $parts[] = $this->compile_element($value);
        }
        return '(' . implode(', ', $parts) . ')';
    }

    private function compile_function(FunctionCall $function): string
    {
        $args = [];
        foreach ($function->arguments as $argument) {
            $args[] = $this->compile_element($argument);
        }
        $sql = $function->name . '(';
        if ($function->distinct) {
            $sql .= 'DISTINCT ';
        }
        $sql .= implode(', ', $args) . ')';
        $over = $function->getOver();
        if ($over !== null) {
            $sql .= ' ' . $this->compile_window($over);
        }
        if ($function->getLabel() !== null) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($function->getLabel());
        }
        return $sql;
    }

    /** OVER 窗口子句。 */
    private function compile_window(Window $window): string
    {
        $parts = [];
        if ($window->getPartitionBy() !== []) {
            $parts[] = 'PARTITION BY ' . implode(', ', array_map(
                fn (SqlElement $e) => $this->compile_element($e),
                $window->getPartitionBy()
            ));
        }
        if ($window->getOrderBy() !== []) {
            $items = [];
            foreach ($window->getOrderBy() as $order) {
                $items[] = $this->compile_element($order->expression)
                    . ($order->ascending ? '' : ' DESC');
            }
            $parts[] = 'ORDER BY ' . implode(', ', $items);
        }
        $frame = $window->getFrame();
        if ($frame !== null && trim($frame) !== '') {
            $parts[] = trim($frame);
        }
        return 'OVER (' . implode(' ', $parts) . ')';
    }

    private function compile_case(CaseExpression $case): string
    {
        $operand = $case->getOperand();
        $sql = 'CASE ';
        if ($operand !== null) {
            $sql .= $this->compile_element($operand) . ' ';
        }
        foreach ($case->getWhens() as [$condition, $result]) {
            $sql .= 'WHEN ' . $this->compile_element($condition)
                . ' THEN ' . $this->compile_case_value($result) . ' ';
        }
        $else = $case->getElseValue();
        if ($else !== null) {
            $sql .= 'ELSE ' . $this->compile_case_value($else) . ' ';
        }
        $sql .= 'END';
        if ($case->getLabel() !== null) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($case->getLabel());
        }
        return $sql;
    }

    /**
     * CASE 分支的值。
     *
     * <p>PostgreSQL 把未定型参数一律推断为 text，{@code CASE ... THEN ? END} 写回整型列
     * 会报类型不匹配；此时按参数的类型渲染成 {@code CAST(? AS INTEGER)}。</p>
     */
    private function compile_case_value(SqlElement $element): string
    {
        if ($this->dialect->requiresCastInCase()
            && $element instanceof BindParameter
            && $element->type !== null) {
            return 'CAST(' . $this->compile_element($element)
                . ' AS ' . $element->type->getSqlType($this->dialect) . ')';
        }
        return $this->compile_element($element);
    }

    /** 列类型（用于类型化绑定）。 */
    private function column_type(string $column): ?\Pbatis\Types\Type
    {
        return null;
    }

    // ---------- 存储过程 / 函数 ----------

    /**
     * 编译存储过程 / 函数调用。
     *
     * <p>参数类型默认按 PHP 值推断；严格类型的数据库（PostgreSQL / Oracle）
     * 会渲染成 {@code CAST(? AS 类型)}，避免「函数不存在（类型不匹配）」。</p>
     */
    private function compile_procedure_call(ProcedureCall $call): string
    {
        $placeholders = [];
        foreach ($call->params as $param) {
            $type = $this->procedure_param_type($param);
            $value = $param instanceof ProcedureParam ? $param->value : $param;
            $this->params[] = new BindParameter($value, null);
            $placeholders[] = $this->render_procedure_placeholder($type);
        }
        return match ($call->mode) {
            ProcedureCall::PROCEDURE => $this->dialect->renderProcedureCall($call->name, $placeholders),
            ProcedureCall::FUNCTION => $this->dialect->renderFunctionCall($call->name, $placeholders),
            ProcedureCall::TABLE_FUNCTION => $this->dialect->renderTableFunctionCall($call->name, $placeholders),
            default => throw PbatisException::argumentError('未知的存储过程调用形态：' . $call->mode),
        };
    }

    /** 参数类型：显式指定优先，否则按 PHP 值推断。 */
    private function procedure_param_type(mixed $param): ?Type
    {
        if ($param instanceof ProcedureParam) {
            return $param->type ?? $this->infer_type($param->value);
        }
        return $this->infer_type($param);
    }

    /** 按 PHP 值推断域类型。 */
    private function infer_type(mixed $value): ?Type
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => new BooleanType(),
            is_int($value) => new IntegerType(),
            is_float($value) => new DoubleType(),
            $value instanceof \DateTimeInterface => new DateTimeType(),
            is_string($value) => new TextType(),
            default => null,
        };
    }

    /** 渲染参数占位符（严格类型数据库需要显式 CAST）。 */
    private function render_procedure_placeholder(?Type $type): string
    {
        if ($type === null || !$this->dialect->requiresCastInProcedureParams()) {
            return '?';
        }
        return 'CAST(? AS ' . $type->getSqlType($this->dialect) . ')';
    }
}
