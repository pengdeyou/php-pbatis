<?php

declare(strict_types=1);

namespace Pbatis;

use Pbatis\Sql\CaseExpression;
use Pbatis\Sql\ClauseList;
use Pbatis\Sql\ColumnRef;
use Pbatis\Sql\Delete;
use Pbatis\Sql\FunctionCall;
use Pbatis\Sql\Insert;
use Pbatis\Sql\Literal;
use Pbatis\Sql\Select;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\UnaryExpression;
use Pbatis\Sql\Update;

/**
 * 便捷函数（对应 PyBatis 的 {@code from pbatis import ...}）。
 *
 * <pre>{@code
 * use function Pbatis\create_engine;
 * use function Pbatis\select;
 * use function Pbatis\insert;
 * }</pre>
 */

/** 创建引擎。 */
function create_engine(string $url, array $options = []): Engine
{
    return new Engine($url, $options);
}

/**
 * 注册引擎事件监听器。
 *
 * <pre>{@code
 * use function Pbatis\listen;
 * use Pbatis\Event\Event;
 *
 * listen($engine, Event::AFTER_CURSOR_EXECUTE, function ($conn, $stmt, $result) {
 *     error_log($stmt->sql);
 * });
 * }</pre>
 */
function listen(Engine $engine, string $event, callable $listener): Engine
{
    return $engine->on($event, $listener);
}

/** 移除引擎事件监听器。 */
function off(Engine $engine, string $event, ?callable $listener = null): Engine
{
    return $engine->off($event, $listener);
}

/** 构造 SELECT（传入表表示选择该表全部列）。 */
function select(SqlElement|Schema\Table ...$columns): Select
{
    return new Select(...$columns);
}

/** 构造 INSERT。 */
function insert(Schema\Table $table): Insert
{
    return new Insert($table);
}

/** 构造 UPDATE。 */
function update(Schema\Table $table): Update
{
    return new Update($table);
}

/** 构造 DELETE。 */
function delete(Schema\Table $table): Delete
{
    return new Delete($table);
}

/** AND 条件组合。 */
function and_(SqlElement ...$clauses): ClauseList
{
    return ClauseList::of(...$clauses);
}

/** OR 条件组合。 */
function or_(SqlElement ...$clauses): ClauseList
{
    $list = ClauseList::of();
    foreach ($clauses as $clause) {
        $list = $list->or($clause);
    }
    return $list;
}

/** NOT 条件。 */
function not_(SqlElement $clause): UnaryExpression
{
    return UnaryExpression::not($clause);
}

/** SQL 字面量（常量字符串 / 表达式片段）。 */
function literal(string $text): Literal
{
    return new Literal($text);
}

/** 函数调用。 */
function func(string $name, mixed ...$arguments): FunctionCall
{
    $elements = [];
    foreach ($arguments as $argument) {
        $elements[] = $argument instanceof SqlElement ? $argument : new ColumnRef(null, (string) $argument);
    }
    return new FunctionCall($name, $elements);
}

/** CASE 表达式。 */
function case_(SqlElement ...$whens): CaseExpression
{
    $case = CaseExpression::of();
    foreach ($whens as $when) {
        if ($when instanceof CaseExpression) {
            $case = $when;
        }
    }
    return $case;
}

/** UNION。 */
function union(Select ...$selects): Select
{
    $first = array_shift($selects);
    if ($first === null) {
        throw new Orm\Exception\PbatisException('UNION 至少需要一条 SELECT');
    }
    foreach ($selects as $select) {
        $first->union($select);
    }
    return $first;
}

/** UNION ALL。 */
function unionAll(Select ...$selects): Select
{
    $first = array_shift($selects);
    if ($first === null) {
        throw new Orm\Exception\PbatisException('UNION ALL 至少需要一条 SELECT');
    }
    foreach ($selects as $select) {
        $first->unionAll($select);
    }
    return $first;
}
