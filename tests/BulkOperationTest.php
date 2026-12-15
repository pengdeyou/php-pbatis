<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Attribute\Version;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Orm\Tenant\TenantContext;
use PHPUnit\Framework\TestCase;

/** 批量插入实体。 */
#[Entity]
#[Table('bulk_items')]
class BulkItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[Column('qty')]
    public ?int $qty = null;

    #[Column('price')]
    public ?float $price = null;
}

/** 批量插入实体（带乐观锁版本列）。 */
#[Entity]
#[Table('bulk_versioned')]
class BulkVersioned extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[Version]
    #[Column('version')]
    public ?int $version = null;
}

/** 批量插入实体（带租户列）。 */
#[Entity]
#[Table('bulk_tenants')]
class BulkTenanted extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[\Pbatis\Orm\Attribute\TenantId]
    #[Column('tenant_id')]
    public ?int $tenantId = null;
}

/**
 * 批量持久化测试：多值 INSERT、CASE WHEN 批量 UPDATE、主键回填。
 */
class BulkOperationTest extends TestCase
{
    private Engine $engine;
    private \Pbatis\Schema\MetaData $metadata;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->metadata = new \Pbatis\Schema\MetaData();

        $registry = new MetadataRegistry();
        $registry->register(BulkItem::class);
        $registry->register(BulkVersioned::class);
        $registry->register(BulkTenanted::class);
        $factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($registry)
            ->build();

        $this->metadata->addTable(new \Pbatis\Schema\Table(
            'bulk_items',
            $this->metadata,
            \Pbatis\Schema\Column::make('id', new \Pbatis\Types\IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            \Pbatis\Schema\Column::make('name', new \Pbatis\Types\StringType(50)),
            \Pbatis\Schema\Column::make('qty', new \Pbatis\Types\IntegerType()),
            \Pbatis\Schema\Column::make('price', new \Pbatis\Types\NumericType(10, 2)),
        ));
        $this->metadata->addTable(new \Pbatis\Schema\Table(
            'bulk_versioned',
            $this->metadata,
            \Pbatis\Schema\Column::make('id', new \Pbatis\Types\IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            \Pbatis\Schema\Column::make('name', new \Pbatis\Types\StringType(50)),
            \Pbatis\Schema\Column::make('version', new \Pbatis\Types\IntegerType()),
        ));
        $this->metadata->addTable(new \Pbatis\Schema\Table(
            'bulk_tenants',
            $this->metadata,
            \Pbatis\Schema\Column::make('id', new \Pbatis\Types\IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            \Pbatis\Schema\Column::make('name', new \Pbatis\Types\StringType(50)),
            \Pbatis\Schema\Column::make('tenant_id', new \Pbatis\Types\IntegerType()),
        ));
        $this->metadata->createAll($this->engine);

        $this->factory = $factory;
    }

    protected function tearDown(): void
    {
        $this->engine->dispose();
    }

    private SessionFactory $factory;

    public function testBulkInsertWritesAllRows(): void
    {
        $session = $this->factory->openSession();
        $affected = $session->bulkInsert(BulkItem::class, [
            ['name' => '苹果', 'qty' => 10, 'price' => 3.5],
            ['name' => '香蕉', 'qty' => 20, 'price' => 4.25],
            ['name' => '橘子', 'qty' => 30, 'price' => 5.0],
        ]);
        $this->assertSame(3, $affected);

        $rows = $session->query(BulkItem::class)->orderBy('id')->all();
        $this->assertCount(3, $rows);
        $this->assertSame('苹果', $rows[0]->name);
        $this->assertSame(10, $rows[0]->qty);
        $this->assertSame(3.5, (float) $rows[0]->price);
        $session->close();
    }

    public function testBulkInsertUsesSingleStatementForSameColumnSet(): void
    {
        $session = $this->factory->openSession();
        $executed = [];
        $engine = $this->engine;
        $engine->on(\Pbatis\Event\Event::BEFORE_CURSOR_EXECUTE, function ($conn, $stmt) use (&$executed): void {
            $executed[] = $stmt->sql;
        });
        $session->bulkInsert(BulkItem::class, [
            ['name' => 'a', 'qty' => 1, 'price' => 1.0],
            ['name' => 'b', 'qty' => 2, 'price' => 2.0],
            ['name' => 'c', 'qty' => 3, 'price' => 3.0],
        ]);
        $this->assertCount(1, $executed, '相同列集合的行应合并为一条 SQL');
        $this->assertStringContainsString('VALUES', $executed[0]);
        $session->close();
    }

    public function testBulkInsertSplitsOnDifferentColumnSets(): void
    {
        $session = $this->factory->openSession();
        $executed = [];
        $engine = $this->engine;
        $engine->on(\Pbatis\Event\Event::BEFORE_CURSOR_EXECUTE, function ($conn, $stmt) use (&$executed): void {
            $executed[] = $stmt->sql;
        });
        $session->bulkInsert(BulkItem::class, [
            ['name' => 'a', 'qty' => 1, 'price' => 1.0],
            ['name' => 'b', 'qty' => 2],
        ]);
        $this->assertCount(2, $executed, '列集合不同的行应拆成多条 SQL');
        $session->close();
    }

    public function testBulkInsertWithIdsReturnsGeneratedKeys(): void
    {
        $session = $this->factory->openSession();
        $ids = $session->bulkInsertWithIds(BulkItem::class, [
            ['name' => 'x', 'qty' => 1, 'price' => 1.0],
            ['name' => 'y', 'qty' => 2, 'price' => 2.0],
            ['name' => 'z', 'qty' => 3, 'price' => 3.0],
        ]);
        $this->assertCount(3, $ids);
        $this->assertSame([1, 2, 3], array_map('intval', $ids));

        $rows = $session->query(BulkItem::class)->orderBy('id')->all();
        $this->assertSame('x', $rows[0]->name);
        $this->assertSame('z', $rows[2]->name);
        $session->close();
    }

    public function testBulkUpdateUpdatesMatchingRows(): void
    {
        $session = $this->factory->openSession();
        $session->bulkInsert(BulkItem::class, [
            ['name' => 'a', 'qty' => 1, 'price' => 1.0],
            ['name' => 'b', 'qty' => 2, 'price' => 2.0],
            ['name' => 'c', 'qty' => 3, 'price' => 3.0],
        ]);

        $affected = $session->bulkUpdate(BulkItem::class, [
            ['id' => 1, 'name' => 'A'],
            ['id' => 3, 'name' => 'C'],
        ]);
        $this->assertSame(2, $affected);

        $rows = $session->query(BulkItem::class)->orderBy('id')->all();
        $this->assertSame('A', $rows[0]->name);
        $this->assertSame('b', $rows[1]->name, '未指定的行不应被修改');
        $this->assertSame('C', $rows[2]->name);
        $session->close();
    }

    public function testBulkUpdateMergesIntoSingleStatement(): void
    {
        $session = $this->factory->openSession();
        $session->bulkInsert(BulkItem::class, [
            ['name' => 'a', 'qty' => 1, 'price' => 1.0],
            ['name' => 'b', 'qty' => 2, 'price' => 2.0],
        ]);
        $executed = [];
        $engine = $this->engine;
        $engine->on(\Pbatis\Event\Event::BEFORE_CURSOR_EXECUTE, function ($conn, $stmt) use (&$executed): void {
            $executed[] = $stmt->sql;
        });
        $session->bulkUpdate(BulkItem::class, [
            ['id' => 1, 'name' => 'A'],
            ['id' => 2, 'name' => 'B'],
        ]);
        $this->assertCount(1, $executed, '相同列集合的更新应合并为一条 SQL');
        $this->assertStringContainsString('CASE', $executed[0]);
        $session->close();
    }

    public function testBulkUpdateNumericColumnKeepsType(): void
    {
        $session = $this->factory->openSession();
        $session->bulkInsert(BulkItem::class, [
            ['name' => 'a', 'qty' => 1, 'price' => 1.5],
            ['name' => 'b', 'qty' => 2, 'price' => 2.5],
        ]);
        $session->bulkUpdate(BulkItem::class, [
            ['id' => 1, 'qty' => 111, 'price' => 9.99],
            ['id' => 2, 'qty' => 222, 'price' => 8.88],
        ]);
        $rows = $session->query(BulkItem::class)->orderBy('id')->all();
        $this->assertSame(111, $rows[0]->qty);
        $this->assertSame(222, $rows[1]->qty);
        $this->assertSame(9.99, (float) $rows[0]->price);
        $this->assertSame(8.88, (float) $rows[1]->price);
        $session->close();
    }

    public function testBulkUpdateRequiresPrimaryKey(): void
    {
        $session = $this->factory->openSession();
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('缺少主键值');
        $session->bulkUpdate(BulkItem::class, [['name' => 'x']]);
    }

    public function testBulkUpdateRejectsUnknownColumn(): void
    {
        $session = $this->factory->openSession();
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('没有列');
        $session->bulkUpdate(BulkItem::class, [['id' => 1, 'nope' => 'x']]);
    }

    public function testBulkInsertRejectsUnknownColumn(): void
    {
        $session = $this->factory->openSession();
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('没有列');
        $session->bulkInsert(BulkItem::class, [['nope' => 'x']]);
    }

    public function testBulkInsertFillsVersionInitialValue(): void
    {
        $session = $this->factory->openSession();
        $session->bulkInsert(BulkVersioned::class, [
            ['name' => 'a'],
            ['name' => 'b'],
        ]);
        $rows = $session->query(BulkVersioned::class)->orderBy('id')->all();
        $this->assertSame(1, $rows[0]->version);
        $this->assertSame(1, $rows[1]->version);
        $session->close();
    }

    public function testBulkInsertFillsTenantColumn(): void
    {
        $session = $this->factory->openSession();
        TenantContext::set(7);
        try {
            $session->bulkInsert(BulkTenanted::class, [['name' => 'a'], ['name' => 'b']]);
            $rows = $session->query(BulkTenanted::class)->orderBy('id')->all();
            $this->assertSame(7, $rows[0]->tenantId);
            $this->assertSame(7, $rows[1]->tenantId);
        } finally {
            TenantContext::clear();
        }
        $session->close();
    }

    public function testBulkInsertWithExplicitIdsKeepsOrder(): void
    {
        $session = $this->factory->openSession();
        $ids = $session->bulkInsertWithIds(BulkItem::class, [
            ['id' => 100, 'name' => 'a', 'qty' => 1, 'price' => 1.0],
            ['id' => 101, 'name' => 'b', 'qty' => 2, 'price' => 2.0],
        ]);
        $this->assertSame([100, 101], array_map('intval', $ids));
        $session->close();
    }

    public function testBulkInsertEmptyInputIsNoop(): void
    {
        $session = $this->factory->openSession();
        $this->assertSame(0, $session->bulkInsert(BulkItem::class, []));
        $this->assertSame(0, $session->bulkUpdate(BulkItem::class, []));
        $this->assertSame([], $session->bulkInsertWithIds(BulkItem::class, []));
        $session->close();
    }

    public function testBulkInsertSplitsWhenParamsExceedLimit(): void
    {
        $session = $this->factory->openSession();
        $rows = [];
        for ($i = 0; $i < 400; $i++) {
            $rows[] = ['name' => 'n' . $i, 'qty' => $i, 'price' => 1.0];
        }
        $executed = [];
        $engine = $this->engine;
        $engine->on(\Pbatis\Event\Event::BEFORE_CURSOR_EXECUTE, function ($conn, $stmt) use (&$executed): void {
            $executed[] = $stmt->sql;
        });
        $affected = $session->bulkInsert(BulkItem::class, $rows);
        $this->assertSame(400, $affected);
        $this->assertGreaterThan(1, count($executed), '超出参数上限时应拆批');
        $this->assertCount(400, $session->query(BulkItem::class)->all());
        $session->close();
    }

    // ---------- 实体级批量 ----------

    public function testBulkSaveInsertsEntitiesWithoutPrimaryKey(): void
    {
        $session = $this->factory->openSession();
        $a = new BulkItem();
        $a->name = '甲';
        $a->qty = 1;
        $a->price = 1.5;
        $b = new BulkItem();
        $b->name = '乙';
        $b->qty = 2;
        $b->price = 2.5;

        $affected = $session->bulkSave([$a, $b]);
        $this->assertSame(2, $affected);
        $this->assertNotNull($a->id, '自增主键应回填到实体');
        $this->assertNotNull($b->id);
        $this->assertNotSame($a->id, $b->id);

        $rows = $session->query(BulkItem::class)->orderBy('id')->all();
        $this->assertCount(2, $rows);
        $this->assertSame('甲', $rows[0]->name);
        $this->assertSame(1.5, (float) $rows[0]->price);
        $session->close();
    }

    public function testBulkSaveUpdatesEntitiesWithPrimaryKey(): void
    {
        $session = $this->factory->openSession();
        $a = new BulkItem();
        $a->name = '原名';
        $a->qty = 1;
        $a->price = 1.0;
        $session->bulkSave([$a]);

        $a->name = '新名';
        $b = new BulkItem();
        $b->name = '另一个';
        $b->qty = 2;
        $b->price = 2.0;

        $affected = $session->bulkSave([$a, $b]);
        $this->assertSame(2, $affected, '一个更新、一个插入');

        $rows = $session->query(BulkItem::class)->orderBy('id')->all();
        $this->assertCount(2, $rows);
        $this->assertSame('新名', $rows[0]->name, '有主键的实体应被更新');
        $this->assertSame('另一个', $rows[1]->name);
        $session->close();
    }

    public function testBulkSaveAndGetIdsReturnsIdsInOrder(): void
    {
        $session = $this->factory->openSession();
        $a = new BulkItem();
        $a->name = '一';
        $b = new BulkItem();
        $b->name = '二';
        $ids = $session->bulkSaveAndGetIds([$a, $b]);
        $this->assertCount(2, $ids);
        $this->assertSame($a->id, $ids[0]);
        $this->assertSame($b->id, $ids[1]);
        $session->close();
    }

    public function testBulkSaveUsesSingleStatementPerColumnSet(): void
    {
        $session = $this->factory->openSession();
        $entities = [];
        for ($i = 0; $i < 3; $i++) {
            $e = new BulkItem();
            $e->name = 'n' . $i;
            $e->qty = $i;
            $e->price = 1.0;
            $entities[] = $e;
        }
        $executed = [];
        $engine = $this->engine;
        $engine->on(\Pbatis\Event\Event::BEFORE_CURSOR_EXECUTE, function ($conn, $stmt) use (&$executed): void {
            $executed[] = $stmt->sql;
        });
        $session->bulkSave($entities);
        $this->assertCount(1, $executed, '同类型实体应合并为一条 SQL');
        $session->close();
    }

    public function testBulkRemoveDeletesEntities(): void
    {
        $session = $this->factory->openSession();
        $entities = [];
        for ($i = 0; $i < 3; $i++) {
            $e = new BulkItem();
            $e->name = 'n' . $i;
            $e->qty = $i;
            $e->price = 1.0;
            $entities[] = $e;
        }
        $session->bulkSave($entities);
        $this->assertCount(3, $session->query(BulkItem::class)->all());

        $removed = $session->bulkRemove([$entities[0], $entities[2]]);
        $this->assertSame(2, $removed);
        $remaining = $session->query(BulkItem::class)->all();
        $this->assertCount(1, $remaining);
        $this->assertSame($entities[1]->id, $remaining[0]->id);
        $session->close();
    }

    public function testBulkRemoveRejectsEntityWithoutPrimaryKey(): void
    {
        $session = $this->factory->openSession();
        $e = new BulkItem();
        $e->name = '无主键';
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('没有主键值');
        $session->bulkRemove([$e]);
    }

    public function testBulkSaveEmptyInputIsNoop(): void
    {
        $session = $this->factory->openSession();
        $this->assertSame(0, $session->bulkSave([]));
        $this->assertSame(0, $session->bulkRemove([]));
        $this->assertSame([], $session->bulkSaveAndGetIds([]));
        $session->close();
    }
}
