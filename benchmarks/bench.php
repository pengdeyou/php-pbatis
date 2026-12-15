<?php

declare(strict_types=1);

/**
 * pbatis 性能基准脚本（无第三方依赖）。
 *
 * 用法：
 *   php benchmarks/bench.php                       # SQLite 内存库
 *   php benchmarks/bench.php mysql                 # MySQL 真库
 *   php benchmarks/bench.php postgres              # PostgreSQL 真库
 *   php benchmarks/bench.php all                   # 三者全跑
 *
 * 可通过环境变量覆盖连接串：
 *   HBATIS_BENCH_MYSQL_URL / HBATIS_BENCH_POSTGRES_URL
 *   HBATIS_BENCH_ROWS（默认 5000）
 */

require __DIR__ . '/../vendor/autoload.php';

use Pbatis\Engine;
use Pbatis\Schema\Column;
use Pbatis\Schema\MetaData;
use Pbatis\Schema\Table;
use Pbatis\Sql\Insert;
use Pbatis\Sql\Select;
use Pbatis\Sql\Window;
use Pbatis\Types\IntegerType;
use Pbatis\Types\NumericType;
use Pbatis\Types\StringType;

const URLS = [
    'sqlite' => 'sqlite:///:memory:',
    'mysql' => 'mysql://root:secret@127.0.0.1:53306/testdb',
    'postgres' => 'postgres://postgres:secret@127.0.0.1:55432/testdb',
];


/** 基准用实体。 */
#[\Pbatis\Orm\Attribute\Entity]
#[\Pbatis\Orm\Attribute\Table('bench_orm_rows')]
class BenchRow extends \Pbatis\Orm\Model
{
    #[\Pbatis\Orm\Attribute\Id]
    #[\Pbatis\Orm\Attribute\Column('id', autoincrement: true)]
    public ?int $id = null;

    #[\Pbatis\Orm\Attribute\Column('name', length: 50)]
    public ?string $name = null;

    #[\Pbatis\Orm\Attribute\Column('qty')]
    public ?int $qty = null;
}

/** 纳秒计时。 */
function now(): float
{
    return hrtime(true);
}

/** 毫秒格式化。 */
function ms(float $ns): string
{
    return number_format($ns / 1e6, 2) . ' ms';
}

/** 每秒行数。 */
function rps(int $rows, float $ns): string
{
    return $ns <= 0 ? '-' : number_format($rows / ($ns / 1e9), 0) . ' rows/s';
}

/** 跑一个基准项（预热 + 计时）。 */
function bench(string $name, int $rows, callable $work): array
{
    $work(); // 预热，排除首次编译/连接抖动
    $start = now();
    $work();
    $elapsed = now() - $start;
    return ['name' => $name, 'rows' => $rows, 'ns' => $elapsed];
}

/** 在单个引擎上跑全套基准。 */
function run_bench(string $label, string $url, int $rows): void
{
    echo "\n=== $label ===\n";
    $engine = new Engine($url);
    $meta = new MetaData();
    $table = new Table('bench_rows', $meta,
        Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
        Column::make('dept', new StringType(20)),
        Column::make('seq', new IntegerType()),
        Column::make('amount', new NumericType(10, 2)),
    );
    $meta->drop_all($engine);
    $meta->create_all($engine);

    $results = [];

    // 1) 单行插入
    $results[] = bench('INSERT 单行 × 1000', 1000, function () use ($engine, $table): void {
        $engine->begin(function ($conn) use ($table): void {
            for ($i = 0; $i < 1000; $i++) {
                $conn->execute((new Insert($table))->values([
                    'dept' => 'D' . ($i % 10), 'seq' => $i, 'amount' => $i * 1.5,
                ]));
            }
        });
    });

    // 2) 批量插入（多值）
    $results[] = bench("INSERT 批量 × $rows", $rows, function () use ($engine, $table, $rows): void {
        $batch = [];
        for ($i = 0; $i < $rows; $i++) {
            $batch[] = ['dept' => 'D' . ($i % 10), 'seq' => $i, 'amount' => $i * 1.5];
        }
        $engine->begin(function ($conn) use ($table, $batch): void {
            $conn->execute((new Insert($table))->values($batch));
        });
    });

    // 3) 主键点查（走索引）
    $results[] = bench('SELECT 主键点查 × 1000', 1000, function () use ($engine, $table): void {
        for ($i = 1; $i <= 1000; $i++) {
            $engine->execute((new Select())->select_from($table)->where($table->c->id->eq($i)))->first();
        }
    });

    // 4) 条件列表查询（返回 500 行）
    $results[] = bench('SELECT 列表（500 行）× 100 次', 500, function () use ($engine, $table): void {
        for ($i = 0; $i < 100; $i++) {
            $engine->execute((new Select())->select_from($table)
                ->where($table->c->dept->eq('D3'))
                ->order_by($table->c->seq->desc())
                ->limit(500))->all();
        }
    });

    // 5) 聚合 + GROUP BY
    $results[] = bench('SELECT 聚合 GROUP BY', 1, function () use ($engine, $table): void {
        $engine->execute((new Select())
            ->select($table->c->dept, $table->c->amount->sum()->label('total'),
                $table->c->id->count()->label('cnt'))
            ->select_from($table)
            ->group_by($table->c->dept))->all();
    });

    // 6) 窗口函数
    $results[] = bench('SELECT 窗口函数（ROW_NUMBER）', 1, function () use ($engine, $table): void {
        $win = Window::of()->partition_by($table->c->dept)->order_by($table->c->amount->desc());
        $engine->execute((new Select())
            ->select($table->c->dept, $table->c->id->row_number()->over($win)->label('rn'))
            ->select_from($table))->all();
    });

    // 7) ORM 逐条插入 vs 批量插入
    $ormTable = new Table('bench_orm_rows', $meta,
        Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
        Column::make('name', new StringType(50)),
        Column::make('qty', new IntegerType()),
    );
    $meta->drop_all($engine);
    $meta->create_all($engine);
    $registry = new \Pbatis\Orm\MetadataRegistry();
    $registry->register(BenchRow::class);
    $factory = \Pbatis\Orm\SessionFactory::builder()->engine($engine)->registry($registry)->build();

    $n = 1000;
    $results[] = bench("ORM 逐条插入 × $n", $n, function () use ($factory, $n): void {
        $session = $factory->open_session();
        for ($i = 0; $i < $n; $i++) {
            $row = new BenchRow();
            $row->name = 'N' . $i;
            $row->qty = $i;
            $session->add($row);
            $session->commit();
        }
        $session->close();
    });

    $results[] = bench("ORM 批量插入 × $n", $n, function () use ($factory, $n): void {
        $session = $factory->open_session();
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['name' => 'N' . $i, 'qty' => $i];
        }
        $session->bulk_insert(BenchRow::class, $rows);
        $session->close();
    });

    // 输出表格
    printf("%-32s %14s %16s\n", '场景', '耗时', '吞吐');
    printf("%-32s %14s %16s\n", str_repeat('-', 32), str_repeat('-', 14), str_repeat('-', 16));
    foreach ($results as $r) {
        printf("%-32s %14s %16s\n", $r['name'], ms($r['ns']), rps($r['rows'], $r['ns']));
    }

    $meta->drop_all($engine);
    $engine->dispose();
}

$target = $argv[1] ?? 'sqlite';
$rows = (int) (getenv('HBATIS_BENCH_ROWS') ?: 5000);

if ($target === 'all') {
    foreach (['sqlite', 'mysql', 'postgres'] as $db) {
        $url = getenv('HBATIS_BENCH_' . strtoupper($db) . '_URL') ?: URLS[$db];
        try {
            run_bench(ucfirst($db), $url, $rows);
        } catch (Throwable $e) {
            echo "\n=== " . ucfirst($db) . " 跳过：" . substr($e->getMessage(), 0, 120) . " ===\n";
        }
    }
} else {
    if (!isset(URLS[$target])) {
        fwrite(STDERR, "未知目标：$target（可选 sqlite / mysql / postgres / all）\n");
        exit(1);
    }
    $url = getenv('HBATIS_BENCH_' . strtoupper($target) . '_URL') ?: URLS[$target];
    run_bench(ucfirst($target), $url, $rows);
}
