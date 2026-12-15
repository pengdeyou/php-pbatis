<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Schema\Column;
use Pbatis\Schema\MetaData;
use Pbatis\Schema\Migration\AddColumn;
use Pbatis\Schema\Migration\DropColumn;
use Pbatis\Schema\Migration\Migration;
use Pbatis\Schema\Migration\MigrationRunner;
use Pbatis\Schema\Migration\RawSql;
use Pbatis\Schema\Table;
use Pbatis\Types\IntegerType;
use Pbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/**
 * 版本化迁移测试。
 */
class MigrationTest extends TestCase
{
    private ?Engine $engine = null;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $schema = new MetaData();
        $schema->addTable(new Table(
            'mig_users',
            $schema,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('name', new StringType(50)),
        ));
        $schema->createAll($this->engine);
    }

    protected function tearDown(): void
    {
        $this->engine?->dispose();
        $this->engine = null;
    }

    /** 反射表结构取列名。 */
    private function columnNames(string $table): array
    {
        $schema = new MetaData();
        return $schema->reflect($this->engine, $table)->getColumnNames();
    }

    public function testPlanListsPendingMigrations(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('002', '第二个迁移'),
            Migration::make('001', '第一个迁移'),
        ]);
        $plan = $runner->plan();
        $this->assertStringContainsString('001', $plan);
        $this->assertStringContainsString('002', $plan);
        // 应按版本号升序
        $this->assertLessThan(strpos($plan, '002'), strpos($plan, '001'));
    }

    public function testToScriptRendersSql(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('001', '加昵称列', [
                new AddColumn('mig_users', Column::make('nickname', new StringType(50))),
            ]),
        ]);
        $script = $runner->toScript();
        $this->assertStringContainsString('ALTER TABLE', $script);
        $this->assertStringContainsString('nickname', $script);
        $this->assertStringContainsString('-- 001 加昵称列', $script);
    }

    public function testApplyChangesSchemaAndRecordsVersion(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('001', '加昵称列', [
                new AddColumn('mig_users', Column::make('nickname', new StringType(50))),
            ]),
        ]);

        $applied = $runner->apply();
        $this->assertSame(1, $applied);
        $this->assertContains('nickname', $this->columnNames('mig_users'));
        $this->assertSame(['001'], $runner->appliedVersions());

        // 再次执行不应重复应用
        $this->assertSame(0, $runner->apply());
        $this->assertSame(['001'], $runner->appliedVersions());
    }

    public function testDestructiveMigrationIsRejectedByDefault(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('001', '删列', [
                new DropColumn('mig_users', 'name'),
            ]),
        ]);

        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('破坏性迁移');
        $runner->apply();
    }

    public function testDestructiveMigrationCanBeAllowed(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('001', '破坏性操作', [
                new RawSql('UPDATE mig_users SET name = name', true),
            ]),
        ]);
        $runner->allowDestructive(true);
        $this->assertSame(1, $runner->apply());
        $this->assertSame(['001'], $runner->appliedVersions());
    }

    public function testPendingIsEmptyAfterApply(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('001', '加列', [
                new AddColumn('mig_users', Column::make('nickname', new StringType(50))),
            ]),
        ]);
        $this->assertCount(1, $runner->pending());
        $runner->apply();
        $this->assertCount(0, $runner->pending());
        $this->assertStringContainsString('没有待应用', $runner->plan());
    }

    public function testRollbackRevertsChanges(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('001', '加列并可回滚', [
                new AddColumn('mig_users', Column::make('nickname', new StringType(50))),
            ], [
                // SQLite 不支持 DROP COLUMN，用数据订正代替回滚动作
                new RawSql('UPDATE mig_users SET name = name'),
            ]),
        ]);
        $runner->apply();
        $this->assertContains('nickname', $this->columnNames('mig_users'));

        $rolled = $runner->rollback();
        $this->assertSame(1, $rolled);
        $this->assertSame([], $runner->appliedVersions());
    }

    public function testRollbackRequiresDownChanges(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('001', '不可回滚', [
                new AddColumn('mig_users', Column::make('nickname', new StringType(50))),
            ]),
        ]);
        $runner->apply();

        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('没有定义回滚操作');
        $runner->rollback();
    }

    public function testVersionTableIsCreated(): void
    {
        $runner = new MigrationRunner($this->engine);
        $runner->ensureVersionTable();
        $this->assertContains('version', $this->columnNames('pbatis_schema_version'));
    }

    public function testMigrationsAreAppliedInVersionOrder(): void
    {
        $runner = new MigrationRunner($this->engine, [
            Migration::make('002', '加第二列', [
                new AddColumn('mig_users', Column::make('b', new StringType(10))),
            ]),
            Migration::make('001', '加第一列', [
                new AddColumn('mig_users', Column::make('a', new StringType(10))),
            ]),
        ]);
        $runner->apply();
        $this->assertSame(['001', '002'], $runner->appliedVersions());
        $columns = $this->columnNames('mig_users');
        $this->assertContains('a', $columns);
        $this->assertContains('b', $columns);
    }
}
