<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Orm\Wrapper\QueryWrapper;
use Pbatis\Orm\Wrapper\UpdateWrapper;
use Pbatis\Schema\Table;
use Pbatis\Sql\Compiler\SqlCompiler;
use Pbatis\Sql\Select;
use Pbatis\Dialect\SqliteDialect;
use PHPUnit\Framework\TestCase;

/**
 * MyBatis-Plus 风格 Wrapper 的行为测试。
 *
 * <p>规范见 gbatis 仓库的 WRAPPER.md（家族共用同一份 ✓）。</p>
 */
class WrapperTest extends TestCase
{
    /** 把条件编译成 SQL 片段。 */
    private function compile(array $conditions): string
    {
        $compiler = new SqlCompiler(new SqliteDialect());
        $select = (new Select())->selectFrom(new Table('t_demo'));
        if ($conditions !== []) {
            $select = $select->where(...$conditions);
        }
        return $compiler->compile($select)->sql;
    }

    public function testComparisonConditions(): void
    {
        $w = new QueryWrapper();
        $w->eq('status', 1)->ne('type', 2)->gt('age', 18)->ge('score', 60)
          ->lt('age', 60)->le('level', 3);
        $sql = $this->compile($w->conditions());
        $this->assertStringContainsString('"status" = ?', $sql);
        $this->assertStringContainsString('"type" <> ?', $sql);
        $this->assertStringContainsString('"age" > ?', $sql);
        $this->assertStringContainsString('"score" >= ?', $sql);
        $this->assertStringContainsString('"age" < ?', $sql);
        $this->assertStringContainsString('"level" <= ?', $sql);
    }

    public function testLikeVariants(): void
    {
        $w = new QueryWrapper();
        $w->like('name', '张%')->likeLeft('email', 'a')->likeRight('code', 'Z')->notLike('x', 'y');
        $sql = $this->compile($w->conditions());
        $this->assertStringContainsString('LIKE', $sql);
        $this->assertSame(4, substr_count($sql, 'LIKE'));
    }

    public function testInAndBetween(): void
    {
        $w = new QueryWrapper();
        $w->in('id', [1, 2, 3])->notIn('kind', ['a'])->between('created', 1, 9);
        $sql = $this->compile($w->conditions());
        $this->assertStringContainsString('IN', $sql);
        // PHP 侧渲染成 NOT (...) ✓（与 IN 组合更通用 ✓）
        $this->assertStringContainsString('NOT (', $sql);
        $this->assertStringContainsString('BETWEEN', $sql);
    }

    public function testNullConditions(): void
    {
        $w = new QueryWrapper();
        $w->isNull('deleted_at')->isNotNull('updated_at');
        $sql = $this->compile($w->conditions());
        $this->assertStringContainsString('IS NULL', $sql);
        $this->assertStringContainsString('IS NOT NULL', $sql);
    }

    public function testOrGroupSemantics(): void
    {
        $w = new QueryWrapper();
        $w->eq('status', 1);
        $w->or(
            (new \Pbatis\Sql\ColumnRef(null, 'name'))->eq('张三'),
            (new \Pbatis\Sql\ColumnRef(null, 'name'))->eq('李四'),
        );
        $sql = $this->compile($w->conditions());
        $this->assertStringContainsString('OR', $sql);
        // OR 组是最后一个条件 ✓（前面条件 AND 之后接 OR 组 ✓）
        // 两个条件之间只有 1 个 OR ✓
        $this->assertSame(1, substr_count($sql, 'OR'));
    }

    public function testProjectionAndOrdering(): void
    {
        $w = new QueryWrapper();
        $w->select('id', 'name')->groupBy('dept')->orderByAsc('created_at')->orderByDesc('id')
          ->limit(10)->offset(20);
        $this->assertSame(['id', 'name'], $w->selects());
        $this->assertSame(['dept'], $w->groupByColumns());
        $this->assertSame(['created_at ASC', 'id DESC'], $w->orderBy());
        $this->assertSame(10, $w->limitValue());
        $this->assertSame(20, $w->offsetValue());
    }

    public function testPageHelper(): void
    {
        $w = new QueryWrapper();
        $w->page(3, 20);
        $this->assertSame(40, $w->offsetValue());
        $this->assertSame(20, $w->limitValue());
    }

    public function testEmptyWrapper(): void
    {
        $w = new QueryWrapper();
        $this->assertTrue($w->isEmpty());
        $w->eq('a', 1);
        $this->assertFalse($w->isEmpty());
    }

    public function testUpdateWrapperSets(): void
    {
        $w = new UpdateWrapper();
        $w->set('status', 2)->setIfPresent('remark', null)->setIfPresent('tag', 'x')
          ->incr('score', 1)->decr('stock', 2);
        $this->assertTrue($w->hasSet());
        $this->assertSame(['status', 'tag'], array_keys($w->values()));
        $this->assertArrayHasKey('score', $w->sqlValues());
        $this->assertSame('score + 1', $w->sqlValues()['score']);
        $this->assertSame('stock - 2', $w->sqlValues()['stock']);
    }
}
