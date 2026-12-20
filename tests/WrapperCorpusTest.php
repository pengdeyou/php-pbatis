<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use PHPUnit\Framework\TestCase;
use Pbatis\Orm\Wrapper\QueryWrapper;
use Pbatis\Orm\Wrapper\UpdateWrapper;
use Pbatis\Sql\ClauseList;
use Pbatis\Sql\Compiler\SqlCompiler;
use Pbatis\Dialect\SqliteDialect;

/**
 * 跨语言 Wrapper 语料（家族共用同一份 ✓）。
 *
 * <p>语料本体在 gbatis 仓库的 wrapper_corpus/corpus.json ✓，
 * 本文件是它的副本 ✓（md5 一致 ✓）。</p>
 *
 * <p>断言的是**结构**（条件条数 + 参数 + 顺序 ✓）——
 * SQL 文本各语言渲染不同（引号 / 占位符 ✓）所以不断言 SQL 串 ✓。</p>
 */
class WrapperCorpusTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $cases = [];

    protected function setUp(): void
    {
        $path = __DIR__ . '/fixtures/wrapper_corpus/corpus.json';
        $this->assertFileExists($path, '语料副本缺失');
        $doc = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($doc);
        $this->cases = $doc['cases'];
        $this->assertNotEmpty($this->cases, '语料为空');
    }

    /** 按语料构造条件。 */
    private function buildConditions(array $ops): array
    {
        $out = [];
        foreach ($ops as $op) {
            switch ($op['op']) {
                case 'and':
                    foreach ($op['conditions'] as $sub) {
                        foreach ($this->buildConditions([$sub]) as $c) {
                            $out[] = $c;
                        }
                    }
                    break;
                case 'or':
                    $group = [];
                    foreach ($op['conditions'] as $sub) {
                        foreach ($this->buildConditions([$sub]) as $c) {
                            $group[] = $c;
                        }
                    }
                    $out[] = count($group) === 1 ? $group[0] : ClauseList::of(...$group)->or();
                    break;
                case 'not':
                    $out[] = \Pbatis\Sql\UnaryExpression::not(
                        $this->buildConditions([$op['condition']])[0]
                    );
                    break;
                default:
                    $out[] = $this->buildOne($op);
            }
        }
        return $out;
    }

    /** 构造单个条件。 */
    private function buildOne(array $op): \Pbatis\Sql\SqlElement
    {
        $col = new \Pbatis\Sql\ColumnRef(null, $op['column']);
        $v = $op['value'] ?? null;
        switch ($op['op']) {
            case 'eq':
                return $col->eq($v);
            case 'ne':
                return $col->ne($v);
            case 'gt':
                return $col->gt($v);
            case 'ge':
                return $col->ge($v);
            case 'lt':
                return $col->lt($v);
            case 'le':
                return $col->le($v);
            case 'like':
                return $col->like((string) $v);
            case 'like_left':
                return $col->like('%' . $v);
            case 'like_right':
                return $col->like($v . '%');
            case 'not_like':
                return $col->notLike((string) $v);
            case 'in':
                return $col->in($v);
            case 'not_in':
                return $col->notIn($v);
            case 'between':
                return $col->between($v[0], $v[1]);
            case 'is_null':
                return $col->isNull();
            case 'is_not_null':
                return $col->isNotNull();
        }
        return $col->eq(1);
    }

    /** 数一个条件里的叶子谓词数（组算它里面的叶子 ✓）。 */
    private function leafCount(\Pbatis\Sql\SqlElement $element): int
    {
        if ($element instanceof ClauseList) {
            $n = 0;
            foreach ($element->getClauses() as $clause) {
                $n += $this->leafCount($clause);
            }
            return $n;
        }
        if ($element instanceof \Pbatis\Sql\UnaryExpression) {
            // NOT 包住一个条件 ✓ IS NULL 这类后缀算 1 个叶子 ✓
            if ($element->operator === 'NOT') {
                return $this->leafCount($element->operand);
            }
            return 1;
        }
        return 1;
    }

    /** 取编译后的参数。 */
    private function paramsOf(array $conditions): array
    {
        if ($conditions === []) {
            return [];
        }
        $compiler = new SqlCompiler(new SqliteDialect());
        $select = (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('t_demo'));
        $select = $select->where(...$conditions);
        return $compiler->compile($select)->getValues();
    }

    /** 语料：查询条件。 */
    public function testQueryCases(): void
    {
        foreach ($this->cases as $case) {
            if (($case['kind'] ?? 'query') !== 'query') {
                continue;
            }
            $w = new QueryWrapper();
            $this->applyOps($w, $case['ops'] ?? []);

            $conditions = $w->conditions();
            // **叶子谓词数** ✓（嵌套方式无关 ✓ 各语言一定相同 ✓）
            $leaves = 0;
            foreach ($conditions as $condition) {
                $leaves += $this->leafCount($condition);
            }
            $this->assertSame(
                $case['expect']['leaf_count'],
                $leaves,
                $case['id'] . ' 叶子谓词数不对'
            );

            $params = $this->paramsOf($conditions);
            $this->assertSame(
                $case['expect']['params'],
                $this->normalize($params),
                $case['id'] . ' 参数不对'
            );
        }
    }

    /** 语料：更新设置。 */
    public function testUpdateCases(): void
    {
        foreach ($this->cases as $case) {
            if (($case['kind'] ?? '') !== 'update') {
                continue;
            }
            $w = new UpdateWrapper();
            foreach ($case['sets'] ?? [] as $set) {
                switch ($set['op']) {
                    case 'set':
                        $w->set($set['column'], $set['value']);
                        break;
                    case 'set_if_present':
                        $w->setIfPresent($set['column'], $set['value']);
                        break;
                    case 'set_if_present_null':
                        $w->setIfPresent($set['column'], null);
                        break;
                    case 'incr':
                        $w->incr($set['column'], (int) $set['value']);
                        break;
                    case 'decr':
                        $w->decr($set['column'], (int) $set['value']);
                        break;
                    case 'set_sql':
                        $w->setSql($set['column'], (string) $set['value']);
                        break;
                }
            }
            $actual = count($w->values()) + count($w->sqlValues());
            $this->assertSame(
                $case['expect']['set_count'],
                $actual,
                $case['id'] . ' 设置列数不对'
            );
        }
    }

    /** 把语料里的操作套到 Wrapper 上。 */
    private function applyOps(QueryWrapper $w, array $ops): void
    {
        foreach ($ops as $op) {
            switch ($op['op']) {
                case 'eq':
                    $w->eq($op['column'], $op['value']);
                    break;
                case 'ne':
                    $w->ne($op['column'], $op['value']);
                    break;
                case 'gt':
                    $w->gt($op['column'], $op['value']);
                    break;
                case 'ge':
                    $w->ge($op['column'], $op['value']);
                    break;
                case 'lt':
                    $w->lt($op['column'], $op['value']);
                    break;
                case 'le':
                    $w->le($op['column'], $op['value']);
                    break;
                case 'like':
                    $w->like($op['column'], (string) $op['value']);
                    break;
                case 'like_left':
                    $w->likeLeft($op['column'], (string) $op['value']);
                    break;
                case 'like_right':
                    $w->likeRight($op['column'], (string) $op['value']);
                    break;
                case 'not_like':
                    $w->notLike($op['column'], (string) $op['value']);
                    break;
                case 'in':
                    $w->in($op['column'], $op['value']);
                    break;
                case 'not_in':
                    $w->notIn($op['column'], $op['value']);
                    break;
                case 'between':
                    $w->between($op['column'], $op['value'][0], $op['value'][1]);
                    break;
                case 'is_null':
                    $w->isNull($op['column']);
                    break;
                case 'is_not_null':
                    $w->isNotNull($op['column']);
                    break;
                case 'or':
                    $group = [];
                    foreach ($op['conditions'] as $sub) {
                        $group[] = $this->buildOne($sub);
                    }
                    $w->or($group[0], ...array_slice($group, 1));
                    break;
                case 'and':
                    foreach ($op['conditions'] as $sub) {
                        $w->and($this->buildOne($sub));
                    }
                    break;
                case 'not':
                    $w->not($this->buildOne($op['condition']));
                    break;
            }
        }
    }

    /** JSON 解出来的数字是 float ✓ → 统一成 int ✓。 */
    private function normalize(array $values): array
    {
        return array_map(static fn ($v) => is_float($v) && $v == (int) $v ? (int) $v : $v, $values);
    }
}
