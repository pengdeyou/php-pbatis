<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Schema\Column;
use Pbatis\Schema\Index;
use Pbatis\Schema\MetaData;
use Pbatis\Schema\Table;
use Pbatis\Types\IntegerType;
use Pbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/**
 * DDL 幂等测试：建表 / 建索引可以反复执行。
 */
class DdlTest extends TestCase
{
    private ?Engine $engine = null;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
    }

    protected function tearDown(): void
    {
        $this->engine?->dispose();
        $this->engine = null;
    }

    private function schema(): MetaData
    {
        $schema = new MetaData();
        $table = new Table(
            'ddl_items',
            $schema,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('name', new StringType(50)),
        );
        $table->addIndex(Index::of('idx_ddl_items_name', ['name']));
        $schema->addTable($table);
        return $schema;
    }

    public function testCreateAllIsIdempotent(): void
    {
        $schema = $this->schema();
        $schema->createAll($this->engine);
        // 第二次不应报错
        $schema->createAll($this->engine);
        $this->assertTrue($schema->tableExists($this->engine, 'ddl_items'));
    }

    public function testCreateAllStillCreatesNewTables(): void
    {
        $schema = $this->schema();
        $schema->createAll($this->engine);

        // 再加一张新表，重复执行应把新表建上
        $schema->addTable(new Table(
            'ddl_more',
            $schema,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
        ));
        $schema->createAll($this->engine);

        $this->assertTrue($schema->tableExists($this->engine, 'ddl_more'));
        $this->assertTrue($schema->tableExists($this->engine, 'ddl_items'));
    }

    public function testCreateAllSkipsExistingIndexes(): void
    {
        $schema = $this->schema();
        $schema->createAll($this->engine);
        $this->assertTrue($schema->indexExists($this->engine, 'idx_ddl_items_name'));

        // 重复建索引会报错，这里应被跳过
        $schema->createAll($this->engine);
        $this->assertTrue($schema->indexExists($this->engine, 'idx_ddl_items_name'));
    }

    public function testForceCreateAllThrowsOnExistingTable(): void
    {
        $schema = $this->schema();
        $schema->createAll($this->engine);

        $this->expectException(PbatisException::class);
        $schema->createAll($this->engine, true);
    }

    public function testTableAndIndexExistenceReportsFalseForMissing(): void
    {
        $schema = $this->schema();
        $this->assertFalse($schema->tableExists($this->engine, 'not_there'));
        $this->assertFalse($schema->indexExists($this->engine, 'not_there_idx'));
    }

    public function testDropAllIsIdempotent(): void
    {
        $schema = $this->schema();
        $schema->createAll($this->engine);
        $schema->dropAll($this->engine);
        // 重复删除不应报错
        $schema->dropAll($this->engine);
        $this->assertFalse($schema->tableExists($this->engine, 'ddl_items'));
    }
}
