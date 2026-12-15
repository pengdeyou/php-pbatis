<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Orm\Sharding\ShardedSession;
use PHPUnit\Framework\TestCase;

/** 分片实体。 */
#[Entity]
#[Table('shard_orders')]
class ShardOrder extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('user_id')]
    public ?int $userId = null;

    #[Column('amount')]
    public ?float $amount = null;
}

/**
 * 水平分片测试：用两个独立 SQLite 文件库模拟两个分片。
 */
class ShardingTest extends TestCase
{
    private string $dir = '';
    private string $masterPath = '';
    private string $shard0Path = '';
    private string $shard1Path = '';

    /** @var Engine[] */
    private array $engines = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pbatis_shard_' . getmypid() . '_' . uniqid();
        mkdir($this->dir, 0777, true);
        $this->masterPath = $this->dir . '/master.db';
        $this->shard0Path = $this->dir . '/shard0.db';
        $this->shard1Path = $this->dir . '/shard1.db';
    }

    protected function tearDown(): void
    {
        foreach ($this->engines as $engine) {
            $engine->dispose();
        }
        $this->engines = [];
        foreach ([$this->masterPath, $this->shard0Path, $this->shard1Path] as $path) {
            if ($path !== '' && file_exists($path)) {
                unlink($path);
            }
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    private function engine(string $path): Engine
    {
        $engine = new Engine('sqlite://' . $path);
        $this->engines[] = $engine;
        return $engine;
    }

    private function registry(): MetadataRegistry
    {
        $registry = new MetadataRegistry();
        $registry->register(ShardOrder::class);
        return $registry;
    }

    /** 分片工厂：s0 / s1 两个分片，按 user_id 奇偶路由。 */
    private function factory(): SessionFactory
    {
        return SessionFactory::builder()
            ->engine($this->engine($this->masterPath))
            ->registry($this->registry())
            ->shards([
                's0' => $this->engine($this->shard0Path),
                's1' => $this->engine($this->shard1Path),
            ])
            ->shardColumn('user_id')
            ->shardResolver(static fn (mixed $value, array $ids): string => $ids[(int) $value % count($ids)])
            ->build();
    }

    /** 直接查某个分片库的原始行。 */
    private function rowsIn(string $path): array
    {
        $engine = new Engine('sqlite://' . $path);
        try {
            return $engine->execute(
                (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('shard_orders'))
            )->all();
        } finally {
            $engine->dispose();
        }
    }

    private function order(int $userId, float $amount): ShardOrder
    {
        $order = new ShardOrder();
        $order->userId = $userId;
        $order->amount = $amount;
        return $order;
    }

    public function testFactoryCreatesTablesOnEveryShard(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $this->assertCount(0, $this->rowsIn($this->shard0Path));
        $session = $factory->openSession();
        $this->assertInstanceOf(ShardedSession::class, $session);
        $session->close();
    }

    public function testWriteIsRoutedByShardKey(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $session->add($this->order(1, 10.0));   // → s1
        $session->add($this->order(2, 20.0));   // → s0
        $session->add($this->order(3, 30.0));   // → s1
        $session->commit();
        $session->close();

        $shard0 = $this->rowsIn($this->shard0Path);
        $shard1 = $this->rowsIn($this->shard1Path);
        $this->assertCount(1, $shard0);
        $this->assertSame(2, (int) $shard0[0]['user_id']);
        $this->assertCount(2, $shard1);
        $this->assertSame(1, (int) $shard1[0]['user_id']);
        $this->assertSame(3, (int) $shard1[1]['user_id']);
    }

    public function testListQueryMergesAllShards(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $session->add($this->order(1, 10.0));
        $session->add($this->order(2, 20.0));
        $session->add($this->order(3, 30.0));
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $rows = $reader->query(ShardOrder::class)->all();
        $this->assertCount(3, $rows, '跨分片查询应合并结果');
        $reader->close();
    }

    public function testQueryWithShardKeyHitsOnlyOneShard(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $session->add($this->order(1, 10.0));
        $session->add($this->order(2, 20.0));
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $rows = $reader->query(ShardOrder::class)->filterBy(['userId' => 2])->all();
        $this->assertCount(1, $rows);
        $this->assertSame(20.0, (float) $rows[0]->amount);
        $reader->close();
    }

    public function testGetByPrimaryKeySearchesAllShards(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $session->add($this->order(2, 20.0));   // → s0
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $found = $reader->get(ShardOrder::class, 1);
        $this->assertNotNull($found, '按主键查应遍历分片');
        $this->assertSame(2, $found->userId);
        $reader->close();
    }

    public function testUpdateAndDeleteAreRoutedToOwnerShard(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $order = $this->order(2, 20.0);   // → s0
        $session->add($order);
        $session->commit();
        $session->close();

        // 更新：实体记住所属分片
        $updater = $factory->openSession();
        $entity = $updater->get(ShardOrder::class, 1);
        $this->assertNotNull($entity);
        $entity->amount = 99.0;
        $updater->commit();
        $updater->close();

        $shard0 = $this->rowsIn($this->shard0Path);
        $this->assertSame(99.0, (float) $shard0[0]['amount']);
        $this->assertCount(0, $this->rowsIn($this->shard1Path));

        // 删除：同样落在所属分片
        $deleter = $factory->openSession();
        $toDelete = $deleter->get(ShardOrder::class, 1);
        $this->assertNotNull($toDelete);
        $deleter->delete($toDelete);
        $deleter->commit();
        $deleter->close();

        $this->assertCount(0, $this->rowsIn($this->shard0Path));
    }

    public function testConditionalUpdateWithoutShardKeyAffectsAllShards(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $session->add($this->order(1, 10.0));   // → s1
        $session->add($this->order(2, 10.0));   // → s0
        $session->commit();
        $session->close();

        $updater = $factory->openSession();
        // 条件里没有分片键 → 作用于全部分片
        $affected = $updater->query(ShardOrder::class)->filterBy(['amount' => 10.0])
            ->update(['amount' => 1.0]);
        $this->assertSame(2, $affected, '没有分片键条件时应作用于全部分片');
        $updater->close();

        $this->assertSame(1.0, (float) $this->rowsIn($this->shard0Path)[0]['amount']);
        $this->assertSame(1.0, (float) $this->rowsIn($this->shard1Path)[0]['amount']);
    }

    public function testEntityBulkSaveIsGroupedByShard(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $affected = $session->bulkSave([
            $this->order(1, 10.0),
            $this->order(2, 20.0),
            $this->order(3, 30.0),
        ]);
        $this->assertSame(3, $affected);
        $session->close();

        $this->assertCount(1, $this->rowsIn($this->shard0Path));
        $this->assertCount(2, $this->rowsIn($this->shard1Path));
    }

    public function testForShardPinsAllOperations(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $pinned = $session->forShard('s1');
        $pinned->bulkInsert(ShardOrder::class, [
            ['user_id' => 1, 'amount' => 10.0],
            ['user_id' => 2, 'amount' => 20.0],
        ]);
        $session->close();

        $this->assertCount(0, $this->rowsIn($this->shard0Path));
        $this->assertCount(2, $this->rowsIn($this->shard1Path));
    }

    public function testMappingLevelBulkRequiresPinnedShard(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('必须先指定分片');
        $session->bulkInsert(ShardOrder::class, [
            ['user_id' => 1, 'amount' => 10.0],
        ]);
    }

    public function testUnknownShardIsRejected(): void
    {
        $factory = $this->factory();
        $session = $factory->openSession();
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('未知分片');
        $session->forShard('nope');
    }

    public function testEntityWithoutShardKeyIsRejected(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $order = new ShardOrder();
        $order->amount = 1.0;   // 缺分片键
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('分片键');
        $session->add($order);
        $session->commit();
    }
}
