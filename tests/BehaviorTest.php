<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use PHPUnit\Framework\TestCase;

/**
 * 跨语言行为一致性测试（与 gbatis / jBatis / pbatis 共用编号）。
 *
 * <p>条目编号见 gbatis 仓库的 BEHAVIOR.md：
 * B31 分片写入路由、B32 分片查询命中、B33 分片广播查询、
 * B34 分片计数、B35 分片条件更新与删除。</p>
 */
#[Entity]
#[Table('behavior_shard_orders')]
class BehaviorShardOrder extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('user_id')]
    public ?int $userId = null;

    #[Column('amount')]
    public ?float $amount = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** 跨语言行为一致性测试（分片部分）。 */
class BehaviorTest extends TestCase
{
    /** @var string[] 分片数据库文件 */
    private array $paths = [];

    /** @var Engine[] */
    private array $engines = [];

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pbatis_behavior_' . getmypid() . '_' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->engines as $engine) {
            $engine->dispose();
        }
        $this->engines = [];
        foreach ($this->paths as $path) {
            if ($path !== '' && file_exists($path)) {
                unlink($path);
            }
        }
        $this->paths = [];
        if ($this->dir !== '' && is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    /** 新建一个分片引擎（独立 SQLite 文件，模拟独立数据库分片）。 */
    private function shardEngine(int $index): Engine
    {
        $path = $this->dir . '/shard' . $index . '.db';
        $this->paths[] = $path;
        $engine = new Engine('sqlite://' . $path);
        $this->engines[] = $engine;
        return $engine;
    }

    /** 4 分片的会话工厂，按 user_id 取模路由。 */
    private function factory(): SessionFactory
    {
        $registry = new MetadataRegistry();
        $registry->register(BehaviorShardOrder::class);
        $shards = [];
        for ($i = 0; $i < 4; $i++) {
            $shards['s' . $i] = $this->shardEngine($i);
        }
        return SessionFactory::builder()
            ->engine($this->shardEngine(99))
            ->registry($registry)
            ->shards($shards)
            ->shardColumn('user_id')
            ->shardResolver(static fn (mixed $value, array $ids): string => $ids[abs((int) $value) % count($ids)])
            ->build();
    }

    /** 直接查某个分片库的原始行数。 */
    private function rowCount(int $index): int
    {
        $path = $this->dir . '/shard' . $index . '.db';
        $engine = new Engine('sqlite://' . $path);
        try {
            $result = $engine->execute(
                (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('behavior_shard_orders'))
            );
            return count($result->all());
        } finally {
            $engine->dispose();
        }
    }

    /** 构造实体。 */
    private function order(int $userId, float $amount): BehaviorShardOrder
    {
        $order = new BehaviorShardOrder();
        $order->userId = $userId;
        $order->amount = $amount;
        return $order;
    }

    // ---------- B31 分片写入路由 ----------

    public function testBehavior_B31_ShardWriteRouting(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        $session->add($this->order(42, 10.0));   // 42 % 4 == 2 → s2
        $session->commit();
        $session->close();

        $this->assertSame(1, $this->rowCount(2), 'B31 写操作应路由到 s2');
        foreach ([0, 1, 3] as $index) {
            $this->assertSame(0, $this->rowCount($index), 'B31 其他分片不应有数据');
        }

        // 批量写入按分片键分组：uid 1 → s1，uid 2 → s2
        $batch = $factory->openSession();
        $batch->bulkSave([
            $this->order(1, 1.0),
            $this->order(2, 2.0),
            $this->order(5, 5.0),
            $this->order(6, 6.0),
        ]);
        $batch->close();

        $this->assertSame(2, $this->rowCount(1), 'B31 批量写入应按分片键分组（s1 两条）');
        // s2 另有前面的 uid=42 一条，共 3 条
        $this->assertSame(3, $this->rowCount(2), 'B31 批量写入应按分片键分组（s2 共 3 条）');
    }

    // ---------- B32 分片查询命中 ----------

    public function testBehavior_B32_ShardQueryHit(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        for ($uid = 1; $uid <= 6; $uid++) {
            $session->add($this->order($uid, (float) $uid));
        }
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $rows = $reader->query(BehaviorShardOrder::class)->filterBy(['userId' => 5])->all();
        $this->assertCount(1, $rows, 'B32 带分片键的查询只应返回命中分片的数据');
        $this->assertSame(5.0, (float) $rows[0]->amount);
        $reader->close();
    }

    // ---------- B33 分片广播查询 ----------

    public function testBehavior_B33_ShardBroadcastQuery(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        for ($uid = 1; $uid <= 8; $uid++) {
            $session->add($this->order($uid, (float) $uid));
        }
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $rows = $reader->query(BehaviorShardOrder::class)->all();
        $this->assertCount(8, $rows, 'B33 广播查询应合并全部分片结果');
        $reader->close();

        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(2, $this->rowCount($i), 'B33 每个分片应有 2 条');
        }
    }

    // ---------- B34 分片计数 ----------

    public function testBehavior_B34_ShardCount(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        for ($uid = 1; $uid <= 5; $uid++) {
            $session->add($this->order($uid, (float) $uid));
        }
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $this->assertSame(5, $reader->query(BehaviorShardOrder::class)->count(), 'B34 计数应为各分片之和');
        $this->assertSame(
            1,
            $reader->query(BehaviorShardOrder::class)->filterBy(['userId' => 3])->count(),
            'B34 带分片键的计数只统计命中的分片'
        );
        $reader->close();
    }

    // ---------- B35 分片条件更新与删除 ----------

    public function testBehavior_B35_ShardConditionalUpdateDelete(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        for ($uid = 1; $uid <= 4; $uid++) {
            $session->add($this->order($uid, 1.0));
        }
        $session->commit();
        $session->close();

        // 广播更新：受影响行数为各分片之和
        $updater = $factory->openSession();
        $affected = $updater->query(BehaviorShardOrder::class)->update(['amount' => 2.0]);
        $this->assertSame(4, $affected, 'B35 广播更新应影响所有分片的 4 行');
        $updater->close();

        // 带分片键的更新只作用于命中的分片
        $updater = $factory->openSession();
        $affected = $updater->query(BehaviorShardOrder::class)
            ->filterBy(['userId' => 3])
            ->update(['amount' => 3.0]);
        $this->assertSame(1, $affected, 'B35 带分片键的更新只应影响 1 行');
        $updater->close();

        // 广播删除
        $deleter = $factory->openSession();
        $deleted = $deleter->query(BehaviorShardOrder::class)->filterBy(['amount' => 2.0])->delete();
        $this->assertSame(3, $deleted, 'B35 广播删除应影响 3 行');
        $deleter->close();

        // 只剩 uid=3（amount=3.0）→ s3
        for ($i = 0; $i < 4; $i++) {
            $expected = $i === 3 ? 1 : 0;
            $this->assertSame($expected, $this->rowCount($i), 'B35 删除后各分片行数');
        }
    }

    // ---------- B36 跨分片全局排序 ----------

    public function testBehavior_B36_GlobalOrderAcrossShards(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        // 故意乱序插入，数据分散在多个分片
        $session = $factory->openSession();
        foreach ([[3, 'c'], [1, 'a'], [4, 'd'], [2, 'b']] as [$uid, $name]) {
            $order = $this->order($uid, 1.0);
            $order->name = $name;
            $session->add($order);
        }
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $rows = $reader->query(BehaviorShardOrder::class)->orderBy('name')->all();
        $this->assertCount(4, $rows, 'B36 应返回全部行');
        $names = array_map(static fn (BehaviorShardOrder $o): ?string => $o->name, $rows);
        $this->assertSame(['a', 'b', 'c', 'd'], $names, 'B36 合并后必须全局有序');
        $reader->close();
    }


    // ---------- B37 跨分片分页 ----------

    public function testBehavior_B37_GlobalPageAcrossShards(): void
    {
        $factory = $this->factory();
        $factory->createAll();

        $session = $factory->openSession();
        foreach ([[1, 'a'], [2, 'b'], [3, 'c'], [4, 'd'], [5, 'e']] as [$uid, $name]) {
            $order = $this->order($uid, 1.0);
            $order->name = $name;
            $session->add($order);
        }
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        // 分页必须在合并后统一做：分片内各自 LIMIT 会切错数据
        $rows = $reader->query(BehaviorShardOrder::class)->orderBy('name')->limit(2)->offset(1)->all();
        $names = array_map(static fn (BehaviorShardOrder $o): ?string => $o->name, $rows);
        $this->assertSame(['b', 'c'], $names, 'B37 跨分片分页应基于合并后的有序结果');
        $reader->close();
    }

}
