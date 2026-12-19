<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\Session;
use Pbatis\Orm\SessionFactory;
use Pbatis\Schema\Table as SchemaTable;
use Pbatis\Sql\FunctionCall;
use Pbatis\Sql\Select;

use function Pbatis\select;

/**
 * 跨语言 SQL 语料 · ORM 对照层（PHP 侧）。
 *
 * <p>语料定义「这条 SQL 应该得到什么结果」；本类用 **ORM / 表达式 API** 表达同一条查询，
 * 断言结果与语料里的期望完全一致（复用同一份 expect，不重复写期望值）。
 *
 * <p>与 Python 侧的 ORM 对照层对齐（pbatis/test/sql_corpus/test_sql_corpus_orm.py）。</p>
 */
class SqlCorpusOrmTest extends TestCase
{
    private Engine $engine;
    private SessionFactory $factory;
    private Session $session;

    protected function setUp(): void
    {
        $corpus = self::corpus();
        $this->engine = new Engine('sqlite:///:memory:');
        $pdo = $this->engine->connect()->pdo();
        foreach ($corpus['schema'] as $ddl) {
            $pdo->exec($ddl);
        }
        foreach ($corpus['seeds'] as $seed) {
            $pdo->exec($seed['sql']);
        }

        $registry = new MetadataRegistry();
        $registry->register(CorpusDept::class);
        $registry->register(CorpusUser::class);
        $registry->register(CorpusOrder::class);
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($registry)
            ->build();
        $this->session = $this->factory->openSession();
    }

    protected function tearDown(): void
    {
        $this->session->close();
        $this->engine->dispose();
    }

    /** ---------- 基础查询 ---------- */

    public function testOrmProjectionAndOrder(): void
    {
        $user = $this->table(CorpusUser::class);
        $stmt = select($user->column('id'), $user->column('name'))
            ->selectFrom($user)
            ->orderBy($user->column('id'));
        $this->assertRows('select_projection', $this->rows($stmt));
    }

    public function testOrmWhereComparison(): void
    {
        $user = $this->table(CorpusUser::class);
        $stmt = select($user->column('id'))
            ->selectFrom($user)
            ->where($user->column('age')->gt(35))
            ->orderBy($user->column('id'));
        $this->assertRows('select_where_gt', $this->rows($stmt));

        $stmt = select($user->column('id'))
            ->selectFrom($user)
            ->where($user->column('age')->between(25, 35))
            ->orderBy($user->column('id'));
        $this->assertRows('select_where_between', $this->rows($stmt));
    }

    public function testOrmWhereInAndNull(): void
    {
        $user = $this->table(CorpusUser::class);
        $stmt = select($user->column('id'))
            ->selectFrom($user)
            ->where($user->column('id')->in([1, 3, 5]))
            ->orderBy($user->column('id'));
        $this->assertRows('select_where_in_literal', $this->rows($stmt));

        $stmt = select($user->column('id'))
            ->selectFrom($user)
            ->where($user->column('email')->is_null())
            ->orderBy($user->column('id'));
        $this->assertRows('select_where_is_null', $this->rows($stmt));
    }

    public function testOrmBooleanComposition(): void
    {
        $user = $this->table(CorpusUser::class);
        // dept_id = 1 OR (dept_id = 2 AND age > 30)
        $stmt = select($user->column('id'))
            ->selectFrom($user)
            ->where(
                \Pbatis\Sql\ClauseList::of()->or(
                    $user->column('dept_id')->eq(1),
                    \Pbatis\Sql\ClauseList::of(
                        $user->column('dept_id')->eq(2),
                        $user->column('age')->gt(30)
                    )
                )
            )
            ->orderBy($user->column('id'));
        $this->assertRows('select_where_precedence', $this->rows($stmt));
    }

    public function testOrmDistinctAndPaging(): void
    {
        $user = $this->table(CorpusUser::class);
        $stmt = select($user->column('dept_id'))
            ->selectFrom($user)
            ->distinct()
            ->orderBy($user->column('dept_id'));
        $this->assertRows('select_distinct', $this->rows($stmt));

        $stmt = select($user->column('id'))
            ->selectFrom($user)
            ->orderBy($user->column('id'))
            ->limit(2)
            ->offset(2);
        $this->assertRows('select_limit_offset', $this->rows($stmt));
    }

    /** ---------- JOIN ---------- */

    public function testOrmInnerJoin(): void
    {
        $user = $this->table(CorpusUser::class);
        $order = $this->table(CorpusOrder::class);
        $stmt = select($user->column('id'), $user->column('name'), $order->column('id'))
            ->selectFrom($user)
            ->join($order, $order->column('user_id')->eq($user->column('id')))
            ->where($user->column('id')->eq(1))
            ->orderBy($order->column('id'));
        $sql = $this->session->getEngine()->getCompiler()->compile($stmt)->sql;
        $this->assertStringContainsString('JOIN', $sql);
        $this->assertStringContainsString('ON', $sql);
        $this->assertRows('join_inner', $this->rows($stmt));
    }

    public function testOrmLeftJoinGroupBy(): void
    {
        $user = $this->table(CorpusUser::class);
        $order = $this->table(CorpusOrder::class);
        $cnt = new FunctionCall('COUNT', [$order->column('id')]);
        $stmt = select($user->column('id'), $cnt->label('cnt'))
            ->selectFrom($user)
            ->leftJoin($order, $order->column('user_id')->eq($user->column('id')))
            ->groupBy($user->column('id'))
            ->orderBy($user->column('id'));
        $this->assertRows('join_left', $this->rows($stmt));
    }

    /** ---------- 聚合 ---------- */

    public function testOrmAggregateCount(): void
    {
        $user = $this->table(CorpusUser::class);
        $stmt = select(new FunctionCall('COUNT', [new \Pbatis\Sql\ColumnRef(null, '*')]))
            ->selectFrom($user);
        $this->assertEquals(self::expectValue('agg_count_star'), $this->scalar($stmt));

        $stmt = select(new FunctionCall('COUNT', [$user->column('dept_id')], true))
            ->selectFrom($user);
        $this->assertEquals(self::expectValue('agg_count_distinct'), $this->scalar($stmt));
    }

    public function testOrmGroupByHaving(): void
    {
        $user = $this->table(CorpusUser::class);
        $cnt = new FunctionCall('COUNT', [new \Pbatis\Sql\ColumnRef(null, '*')]);
        $stmt = select($user->column('dept_id'), $cnt->label('cnt'))
            ->selectFrom($user)
            ->groupBy($user->column('dept_id'))
            ->having($cnt->gt(1))
            ->orderBy($user->column('dept_id'));
        $this->assertRows('agg_having', $this->rows($stmt));
    }

    /** ---------- 子查询 ---------- */

    public function testOrmInSubquery(): void
    {
        $user = $this->table(CorpusUser::class);
        $dept = $this->table(CorpusDept::class);
        $sub = select($dept->column('id'))
            ->selectFrom($dept)
            ->where($dept->column('region')->eq('华南'));
        $stmt = select($user->column('id'))
            ->selectFrom($user)
            ->where($user->column('dept_id')->in($sub))
            ->orderBy($user->column('id'));
        $this->assertRows('subquery_in', $this->rows($stmt));
    }

    /** ---------- 写操作 ---------- */

    public function testOrmUpdateAndDeleteWhere(): void
    {
        $user = $this->table(CorpusUser::class);
        $stmt = (new \Pbatis\Sql\Update($user))
            ->set('age', 99)
            ->where($user->column('id')->eq(1));
        $result = $this->session->getEngine()->execute($stmt);
        $this->assertSame(self::expectRowCount('dml_update_where'), $result->rowCount());

        $order = $this->table(CorpusOrder::class);
        $delete = (new \Pbatis\Sql\Delete($order))->where($order->column('status')->eq('CANCEL'));
        $deleted = $this->session->getEngine()->execute($delete);
        $this->assertSame(self::expectRowCount('dml_delete_where'), $deleted->rowCount());
    }

    // ---------- 辅助 ----------

    /** 实体的物理表。 */
    private function table(string $entityClass): SchemaTable
    {
        $metadata = $this->session->getRegistry()->metadataFor($entityClass);
        return $this->session->tableOf($metadata);
    }

    /** 执行语句并按位置取列（同名列不被覆盖）。 */
    private function rows(Select $stmt): array
    {
        return $this->session->getEngine()->execute($stmt)->allNumeric();
    }

    private function scalar(Select $stmt): mixed
    {
        return $this->session->getEngine()->execute($stmt)->scalar();
    }

    private function assertRows(string $id, array $actual): void
    {
        $expected = self::expectRows($id);
        $this->assertCount(count($expected), $actual, $id . '：行数不符');
        foreach ($expected as $index => $row) {
            foreach ($row as $column => $value) {
                $this->assertTrue(
                    $this->valueEquals($actual[$index][$column] ?? null, $value),
                    $id . '：第 ' . $index . ' 行第 ' . $column . ' 列不符，期望='
                        . var_export($value, true) . ' 实际=' . var_export($actual[$index][$column] ?? null, true)
                );
            }
        }
    }

    private function valueEquals(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }
        if (is_numeric($actual) && is_numeric($expected)) {
            return abs((float) $actual - (float) $expected)
                <= max(1e-9, abs((float) $expected) * 1e-9);
        }
        return (string) $actual === (string) $expected;
    }

    // ---------- 语料 ----------

    /** @var array<string, mixed>|null */
    private static ?array $corpus = null;

    private static function corpus(): array
    {
        if (self::$corpus === null) {
            $raw = file_get_contents(__DIR__ . '/fixtures/sql_corpus/corpus.json');
            self::$corpus = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }
        return self::$corpus;
    }

    private static function statement(string $id): array
    {
        foreach (self::corpus()['statements'] as $statement) {
            if ($statement['id'] === $id) {
                return $statement;
            }
        }
        throw new \RuntimeException('找不到语料语句：' . $id);
    }

    private static function expectRows(string $id): array
    {
        return self::statement($id)['expect']['rows'] ?? [];
    }

    private static function expectValue(string $id): mixed
    {
        return self::statement($id)['expect']['value'] ?? null;
    }

    private static function expectRowCount(string $id): int
    {
        return (int) (self::statement($id)['expect']['rowcount'] ?? 0);
    }
}

/** 语料实体：部门。 */
#[Entity]
#[Table('t_dept')]
class CorpusDept extends Model
{
    #[Id]
    #[Column('id')]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('region', length: 50)]
    public ?string $region = null;
}

/** 语料实体：用户。 */
#[Entity]
#[Table('t_user')]
class CorpusUser extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('email', length: 120)]
    public ?string $email = null;

    #[Column('age')]
    public ?int $age = null;

    #[Column('dept_id')]
    public ?int $deptId = null;

    #[Column('balance')]
    public ?float $balance = null;

    #[Column('is_active')]
    public ?int $isActive = null;

    #[Column('created_at', length: 40)]
    public ?string $createdAt = null;
}

/** 语料实体：订单。 */
#[Entity]
#[Table('t_order')]
class CorpusOrder extends Model
{
    #[Id]
    #[Column('id')]
    public ?int $id = null;

    #[Column('user_id')]
    public int $userId = 0;

    #[Column('amount')]
    public ?float $amount = null;

    #[Column('status', length: 20)]
    public string $status = '';

    #[Column('remark', length: 120)]
    public ?string $remark = null;
}
