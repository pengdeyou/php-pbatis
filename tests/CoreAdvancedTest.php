<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Schema\Column;
use Pbatis\Schema\MetaData;
use Pbatis\Schema\Table;
use Pbatis\Sql\Select;
use Pbatis\Sql\Update;
use Pbatis\Sql\Window;
use Pbatis\Types\IntegerType;
use Pbatis\Types\NumericType;
use Pbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/**
 * Core 层高级能力测试：窗口函数、PIVOT / UNPIVOT、递归 CTE、批量 CASE WHEN 更新。
 */
class CoreAdvancedTest extends TestCase
{
    private Engine $engine;
    private MetaData $metadata;
    private Table $sales;
    private Table $wide;
    private Table $employees;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->metadata = new MetaData();

        $this->sales = new Table(
            'adv_sales',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('dept', new StringType(20)),
            Column::make('year', new IntegerType()),
            Column::make('amount', new NumericType(10, 2)),
        );

        $this->wide = new Table(
            'adv_wide',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('label', new StringType(20)),
            Column::make('q1', new NumericType(10, 2)),
            Column::make('q2', new NumericType(10, 2)),
        );

        $this->employees = new Table(
            'adv_employees',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('name', new StringType(20)),
            Column::make('parent_id', new IntegerType()),
        );

        $this->metadata->createAll($this->engine);
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->engine->dispose();
    }

    private function seed(): void
    {
        $this->engine->begin(function ($connection): void {
            $connection->execute((new \Pbatis\Sql\Insert($this->sales))->values([
                ['dept' => 'A', 'year' => 2024, 'amount' => '100.00'],
                ['dept' => 'A', 'year' => 2025, 'amount' => '200.00'],
                ['dept' => 'B', 'year' => 2024, 'amount' => '50.00'],
                ['dept' => 'B', 'year' => 2025, 'amount' => '300.00'],
            ]));
            $connection->execute((new \Pbatis\Sql\Insert($this->wide))->values([
                ['label' => 'x', 'q1' => '1.50', 'q2' => '2.50'],
                ['label' => 'y', 'q1' => '3.50', 'q2' => '4.50'],
            ]));
            $connection->execute((new \Pbatis\Sql\Insert($this->employees))->values([
                ['name' => '老板', 'parent_id' => null],
                ['name' => '经理', 'parent_id' => 1],
                ['name' => '组长', 'parent_id' => 2],
                ['name' => '员工', 'parent_id' => 3],
            ]));
        });
    }

    public function testWindowFunctionRanksWithinPartition(): void
    {
        $select = (new Select())
            ->select(
                $this->sales->dept,
                $this->sales->amount,
                $this->sales->amount->rank()->over(
                    Window::of()->partitionBy($this->sales->dept)->orderBy($this->sales->amount->desc())
                )->label('rk')
            )
            ->selectFrom($this->sales)
            ->orderBy($this->sales->dept, $this->sales->amount->desc());

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(4, $rows);
        $this->assertSame('A', $rows[0]['dept']);
        $this->assertSame(1, (int) $rows[0]['rk']);
        $this->assertSame(2, (int) $rows[1]['rk']);
        $this->assertSame('B', $rows[2]['dept']);
        $this->assertSame(1, (int) $rows[2]['rk']);
        $this->assertSame(2, (int) $rows[3]['rk']);
    }

    public function testWindowFunctionRunningTotal(): void
    {
        $window = Window::of()
            ->partitionBy($this->sales->dept)
            ->orderBy($this->sales->amount)
            ->frame('ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW');

        $select = (new Select())
            ->select(
                $this->sales->dept,
                $this->sales->amount,
                $this->sales->amount->sum()->over($window)->label('running')
            )
            ->selectFrom($this->sales)
            ->orderBy($this->sales->dept, $this->sales->amount);

        $rows = $this->engine->execute($select)->all();
        // A 组：100 → 100+200 = 300（窗口内按金额升序累计）
        $this->assertSame(100.0, (float) $rows[0]['running']);
        $this->assertSame(300.0, (float) $rows[1]['running']);
        // B 组：50 → 50+300 = 350
        $this->assertSame(50.0, (float) $rows[2]['running']);
        $this->assertSame(350.0, (float) $rows[3]['running']);
    }

    public function testRowNumberWindow(): void
    {
        $select = (new Select())
            ->select(
                $this->sales->dept,
                $this->sales->amount->rowNumber()->over(
                    Window::of()->partitionBy($this->sales->dept)->orderBy($this->sales->amount)
                )->label('rn')
            )
            ->selectFrom($this->sales)
            ->orderBy($this->sales->dept, $this->sales->amount);

        $rows = $this->engine->execute($select)->all();
        $this->assertSame(1, (int) $rows[0]['rn']);
        $this->assertSame(2, (int) $rows[1]['rn']);
        $this->assertSame(1, (int) $rows[2]['rn']);
        $this->assertSame(2, (int) $rows[3]['rn']);
    }

    public function testPivotAggregatesCategories(): void
    {
        $select = (new Select())
            ->select($this->sales->dept)
            ->selectFrom($this->sales)
            ->groupBy($this->sales->dept)
            ->pivot($this->sales->amount, [2024, 2025], 'SUM', $this->sales->year)
            ->orderBy($this->sales->dept);

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(2, $rows);
        $this->assertSame('A', $rows[0]['dept']);
        $this->assertSame(100.0, (float) $rows[0]['2024']);
        $this->assertSame(200.0, (float) $rows[0]['2025']);
        $this->assertSame(50.0, (float) $rows[1]['2024']);
        $this->assertSame(300.0, (float) $rows[1]['2025']);
    }

    public function testUnpivotExpandsColumnsToRows(): void
    {
        $select = (new Select())
            ->select($this->wide->id, $this->wide->label)
            ->selectFrom($this->wide)
            ->unpivot(
                [$this->wide->id, $this->wide->label],
                [$this->wide->q1, $this->wide->q2],
                'metric',
                'val'
            )
            ->orderBy($this->wide->id);

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(4, $rows);
        $this->assertSame('q1', $rows[0]['metric']);
        $this->assertSame(1.5, (float) $rows[0]['val']);
        $this->assertSame('q2', $rows[1]['metric']);
        $this->assertSame(2.5, (float) $rows[1]['val']);
        $this->assertSame('x', $rows[0]['label']);
    }

    public function testRecursiveCteBuildsHierarchy(): void
    {
        $tree = new Table('adv_emp_tree');
        $tree->appendColumn(Column::make('id', new IntegerType()));
        $tree->appendColumn(Column::make('name', new StringType(20)));
        $tree->appendColumn(Column::make('parent_id', new IntegerType()));
        $tree->appendColumn(Column::make('depth', new IntegerType()));

        $anchor = (new Select())
            ->select(
                $this->employees->id,
                $this->employees->name,
                $this->employees->parent_id,
                (new \Pbatis\Sql\Literal('0'))->label('depth')
            )
            ->selectFrom($this->employees)
            ->where($this->employees->parent_id->isNull());

        $recursive = (new Select())
            ->select(
                $this->employees->id,
                $this->employees->name,
                $this->employees->parent_id,
                $tree->depth->plus(1)
            )
            ->selectFrom($this->employees)
            ->join($tree, $this->employees->parent_id->eq($tree->id));

        $select = (new Select())
            ->selectFrom($tree)
            ->cteRecursive('adv_emp_tree', $anchor->unionAll($recursive));

        $sql = $this->engine->getCompiler()->compile($select)->sql;
        $this->assertStringContainsString('WITH RECURSIVE', $sql);

        $rows = $this->engine->execute($select)->all();
        $this->assertCount(4, $rows);
        $depths = [];
        foreach ($rows as $row) {
            $depths[(int) $row['depth']][] = $row['name'];
        }
        $this->assertSame(['老板'], $depths[0]);
        $this->assertSame(['经理'], $depths[1]);
        $this->assertSame(['组长'], $depths[2]);
        $this->assertSame(['员工'], $depths[3]);
    }

    public function testBatchUpdateWithCaseWhen(): void
    {
        $update = (new Update($this->sales))
            ->setCase('dept', [
                [$this->sales->amount->gt(150), 'big'],
                [$this->sales->amount->gt(75), 'mid'],
            ], 'small')
            ->where($this->sales->year->eq(2024));

        $affected = $this->engine->execute($update)->rowCount();
        $this->assertSame(2, $affected);

        $rows = $this->engine->execute((new Select())->selectFrom($this->sales)
            ->where($this->sales->year->eq(2024)))->all();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row['dept'];
        }
        $this->assertSame('mid', $byId[1]);
        $this->assertSame('small', $byId[3]);
    }

    public function testUnionInsideSubqueryIsPreserved(): void
    {
        $inner = (new Select())
            ->select($this->sales->dept)
            ->selectFrom($this->sales)
            ->where($this->sales->year->eq(2024))
            ->unionAll(
                (new Select())
                    ->select($this->sales->dept)
                    ->selectFrom($this->sales)
                    ->where($this->sales->year->eq(2025))
            );

        $sql = $this->engine->getCompiler()->compile((new Select())->selectFrom($inner))->sql;
        $this->assertStringContainsString('UNION ALL', $sql);

        $rows = $this->engine->execute((new Select())->selectFrom($inner))->all();
        $this->assertCount(4, $rows);
    }

    public function testUnionInsideCteBodyIsPreserved(): void
    {
        $cte = (new Select())
            ->select($this->sales->dept)
            ->selectFrom($this->sales)
            ->where($this->sales->year->eq(2024))
            ->unionAll(
                (new Select())
                    ->select($this->sales->dept)
                    ->selectFrom($this->sales)
                    ->where($this->sales->year->eq(2025))
            );

        $sql = $this->engine->getCompiler()->compile(
            (new Select())->selectFrom(new Table('adv_cte_probe'))->cte('adv_cte', $cte)
        )->sql;
        $this->assertStringContainsString('UNION ALL', $sql);
    }

    public function testArithmeticOperators(): void
    {
        $select = (new Select())
            ->select($this->sales->amount->plus(10)->label('plus'))
            ->selectFrom($this->sales)
            ->where($this->sales->id->eq(1));

        $rows = $this->engine->execute($select)->all();
        $this->assertSame(110.0, (float) $rows[0]['plus']);
    }
}
