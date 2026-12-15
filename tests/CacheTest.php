<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Cache\ArrayCache;
use Pbatis\Engine;
use Pbatis\Event\Event;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\DiscriminatorColumn;
use Pbatis\Orm\Attribute\DiscriminatorValue;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Inheritance;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Attribute\TenantId;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Orm\Tenant\TenantContext;
use PHPUnit\Framework\TestCase;

/** 可缓存实体。 */
#[Entity]
#[Table('cache_items')]
class CacheItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[Column('qty')]
    public ?int $qty = null;
}

/** 带租户列的实体。 */
#[Entity]
#[Table('cache_tenants')]
class CacheTenanted extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[TenantId]
    #[Column('tenant_id')]
    public ?int $tenantId = null;
}

/** SINGLE_TABLE 继承根实体。 */
#[Entity]
#[Table('cache_vehicles')]
#[Inheritance('SINGLE_TABLE')]
#[DiscriminatorColumn('vtype')]
class CacheVehicle extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** SINGLE_TABLE 子类：小汽车。 */
#[Entity]
#[Table('cache_vehicles')]
#[DiscriminatorValue('car')]
class CacheCar extends CacheVehicle
{
    #[Column('doors')]
    public ?int $doors = null;
}

/**
 * 二级缓存测试：跨会话命中、整表失效、事务隔离、租户隔离、实体类型隔离。
 */
class CacheTest extends TestCase
{
    private Engine $engine;
    private SessionFactory $factory;

    /** @var string[] 已执行的 SQL */
    private array $sqls = [];

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->engine->setCache(new ArrayCache());
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($this->registry())
            ->build();
        $this->factory->createAll();

        // 建表后再开始记录 SQL，避免建表语句干扰计数
        $this->engine->on(
            Event::BEFORE_CURSOR_EXECUTE,
            function ($connection, $statement): void {
                $this->sqls[] = $statement->sql;
            }
        );
    }

    protected function tearDown(): void
    {
        $this->engine->dispose();
    }

    private function registry(): MetadataRegistry
    {
        $registry = new MetadataRegistry();
        $registry->register(CacheItem::class);
        $registry->register(CacheTenanted::class);
        $registry->register(CacheVehicle::class);
        $registry->register(CacheCar::class);
        return $registry;
    }

    /** SELECT 语句执行次数。 */
    private function selectCount(): int
    {
        $count = 0;
        foreach ($this->sqls as $sql) {
            if (str_starts_with(strtoupper(trim($sql)), 'SELECT')) {
                $count++;
            }
        }
        return $count;
    }

    private function seedItem(string $name = '甲', int $qty = 1): CacheItem
    {
        $session = $this->factory->openSession();
        $item = new CacheItem();
        $item->name = $name;
        $item->qty = $qty;
        $session->add($item);
        $session->commit();
        $session->close();
        return $item;
    }

    public function testGetIsCachedAcrossSessions(): void
    {
        $item = $this->seedItem();
        $this->sqls = [];

        $first = $this->factory->openSession();
        $found = $first->get(CacheItem::class, $item->id);
        $this->assertNotNull($found);
        $this->assertSame(1, $this->selectCount());

        $second = $this->factory->openSession();
        $cached = $second->get(CacheItem::class, $item->id);
        $this->assertNotNull($cached);
        $this->assertSame(1, $this->selectCount(), '第二个会话应命中二级缓存');
        $this->assertSame('甲', $cached->name);
        $this->assertNotSame($found, $cached, '跨会话不应共享同一个实体对象');
        $second->close();
        $first->close();
    }

    public function testListQueryIsCached(): void
    {
        $this->seedItem('甲', 1);
        $this->seedItem('乙', 2);
        $this->sqls = [];

        $session = $this->factory->openSession();
        $rows = $session->query(CacheItem::class)->orderBy('id')->all();
        $this->assertCount(2, $rows);
        $this->assertSame(1, $this->selectCount());

        $other = $this->factory->openSession();
        $again = $other->query(CacheItem::class)->orderBy('id')->all();
        $this->assertCount(2, $again);
        $this->assertSame(1, $this->selectCount(), '相同查询应命中二级缓存');
        $this->assertSame('甲', $again[0]->name);
        $other->close();
        $session->close();
    }

    public function testWriteInvalidatesTableCache(): void
    {
        $item = $this->seedItem();
        $this->sqls = [];

        // 预热缓存
        $warm = $this->factory->openSession();
        $warm->get(CacheItem::class, $item->id);
        $this->assertSame(1, $this->selectCount());
        $warm->close();

        // 写入后整表失效
        $writer = $this->factory->openSession();
        $new = new CacheItem();
        $new->name = '乙';
        $new->qty = 2;
        $writer->add($new);
        $writer->commit();
        $writer->close();

        $reader = $this->factory->openSession();
        $reader->get(CacheItem::class, $item->id);
        $this->assertSame(2, $this->selectCount(), '写入后应重新查库');
        $reader->close();
    }

    public function testNativeSqlWriteAlsoInvalidatesCache(): void
    {
        $item = $this->seedItem();
        $this->sqls = [];

        $warm = $this->factory->openSession();
        $warm->get(CacheItem::class, $item->id);
        $this->assertSame(1, $this->selectCount());
        $warm->close();

        // 绕过 ORM 的原生写入同样要失效
        $table = new \Pbatis\Schema\Table('cache_items');
        $this->engine->execute(
            (new \Pbatis\Sql\Insert($table))->values([
                'name' => '原生',
                'qty' => 9,
            ])
        );

        $reader = $this->factory->openSession();
        $reader->get(CacheItem::class, $item->id);
        $this->assertSame(2, $this->selectCount(), '原生写入后应重新查库');
        $reader->close();
    }

    public function testQueryUpdateInvalidatesCache(): void
    {
        $item = $this->seedItem('原名');
        $this->sqls = [];

        $warm = $this->factory->openSession();
        $warm->query(CacheItem::class)->filterBy(['name' => '原名'])->all();
        $this->assertSame(1, $this->selectCount());
        $warm->close();

        $updater = $this->factory->openSession();
        $affected = $updater->query(CacheItem::class)->filterBy(['name' => '原名'])->update(['name' => '新名']);
        $this->assertSame(1, $affected);
        $updater->close();

        $reader = $this->factory->openSession();
        $rows = $reader->query(CacheItem::class)->filterBy(['name' => '新名'])->all();
        $this->assertCount(1, $rows);
        $this->assertSame(2, $this->selectCount(), '更新后缓存应失效');
        $reader->close();
    }

    public function testBulkWriteInvalidatesCache(): void
    {
        $item = $this->seedItem();
        $this->sqls = [];

        $warm = $this->factory->openSession();
        $warm->get(CacheItem::class, $item->id);
        $this->assertSame(1, $this->selectCount());
        $warm->close();

        $writer = $this->factory->openSession();
        $writer->bulkSave([new CacheItem(), new CacheItem()]);
        $writer->close();

        $reader = $this->factory->openSession();
        $reader->get(CacheItem::class, $item->id);
        $this->assertSame(2, $this->selectCount(), '批量写入后应重新查库');
        $reader->close();
    }

    public function testMissingRowIsAlsoCached(): void
    {
        $this->sqls = [];

        $first = $this->factory->openSession();
        $this->assertNull($first->get(CacheItem::class, 999));
        $this->assertSame(1, $this->selectCount());
        $first->close();

        $second = $this->factory->openSession();
        $this->assertNull($second->get(CacheItem::class, 999));
        $this->assertSame(1, $this->selectCount(), '查无此行也应缓存，避免重复往返');
        $second->close();
    }

    public function testTransactionDoesNotUseCache(): void
    {
        $item = $this->seedItem();
        $this->sqls = [];

        $session = $this->factory->openSession();
        $session->begin();
        $session->get(CacheItem::class, $item->id);
        $session->rollback();
        $this->assertSame(1, $this->selectCount());
        $session->close();

        // 事务内的结果没有进缓存，事务外仍需查库
        $outside = $this->factory->openSession();
        $outside->get(CacheItem::class, $item->id);
        $this->assertSame(2, $this->selectCount(), '事务内不写缓存');
        $outside->close();
    }

    public function testTenantIsolation(): void
    {
        TenantContext::call(1, function (): void {
            $session = $this->factory->openSession();
            $item = new CacheTenanted();
            $item->name = '租户一的商品';
            $session->add($item);
            $session->commit();
            $session->close();
        });
        $this->sqls = [];

        $tenantOne = TenantContext::call(1, function (): array {
            return $this->factory->openSession()->query(CacheTenanted::class)->all();
        });
        $this->assertCount(1, $tenantOne);
        $this->assertSame(1, $this->selectCount());

        $tenantTwo = TenantContext::call(2, function (): array {
            return $this->factory->openSession()->query(CacheTenanted::class)->all();
        });
        $this->assertCount(0, $tenantTwo, '不同租户不能共享缓存');
        $this->assertSame(2, $this->selectCount(), '不同租户必须各查一次库');
    }

    public function testEntityTypeIsolation(): void
    {
        $session = $this->factory->openSession();
        $car = new CacheCar();
        $car->name = '小汽车';
        $car->doors = 4;
        $session->add($car);
        $session->commit();
        $session->close();
        $this->sqls = [];

        // 子类查询
        $bySubclass = $this->factory->openSession();
        $found = $bySubclass->get(CacheCar::class, $car->id);
        $this->assertNotNull($found);
        $this->assertSame(4, $found->doors);
        $this->assertSame(1, $this->selectCount());
        $bySubclass->close();

        // 根类查同一行：键含实体类型，必须重新查库
        $byRoot = $this->factory->openSession();
        $root = $byRoot->get(CacheVehicle::class, $car->id);
        $this->assertNotNull($root);
        $this->assertSame(2, $this->selectCount(), '缓存键必须包含实体类型');
        $byRoot->close();
    }

    public function testCacheCanBeDisabled(): void
    {
        $engine = new Engine('sqlite:///:memory:');
        $factory = SessionFactory::builder()
            ->engine($engine)
            ->registry($this->registry())
            ->build();
        $factory->createAll();
        $this->assertNull($engine->getCache());

        $session = $factory->openSession();
        $item = new CacheItem();
        $item->name = '无缓存';
        $session->add($item);
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $this->assertNotNull($reader->get(CacheItem::class, $item->id));
        $this->assertNotNull($reader->get(CacheItem::class, $item->id));
        $reader->close();
        $engine->dispose();
    }

    public function testEngineOptionEnablesCache(): void
    {
        $engine = new Engine('sqlite:///:memory:', ['cache' => ['max_entries' => 16, 'ttl' => 30]]);
        $this->assertNotNull($engine->getCache());
        $stats = $engine->getCache()->getStats();
        $this->assertSame(16, $stats['max_entries']);
        $engine->dispose();
    }

    public function testArrayCacheStoresAndClearsNamespace(): void
    {
        $cache = new ArrayCache();
        $cache->set('t1', 'k', 'v1');
        $cache->set('t1', 'k2', 'v2');
        $cache->set('t2', 'k', 'v3');

        $this->assertSame('v1', $cache->get('t1', 'k'));
        $this->assertNull($cache->get('t1', 'missing'));

        $cache->clear('t1');
        $this->assertNull($cache->get('t1', 'k'));
        $this->assertSame('v3', $cache->get('t2', 'k'));

        $cache->clear();
        $this->assertNull($cache->get('t2', 'k'));
    }

    public function testArrayCacheEvictsLeastRecentlyUsed(): void
    {
        $cache = new ArrayCache(maxEntries: 2);
        $cache->set('ns', 'a', 1);
        $cache->set('ns', 'b', 2);
        $cache->get('ns', 'a');   // a 变成最近使用
        $cache->set('ns', 'c', 3); // 淘汰 b

        $this->assertSame(1, $cache->get('ns', 'a'));
        $this->assertNull($cache->get('ns', 'b'));
        $this->assertSame(3, $cache->get('ns', 'c'));
        $this->assertSame(1, $cache->getStats()['evictions']);
    }

    public function testArrayCacheExpiresByTtl(): void
    {
        $cache = new ArrayCache();
        $cache->set('ns', 'k', 'v', 1);
        $this->assertSame('v', $cache->get('ns', 'k'));
        usleep(1_100_000);
        $this->assertNull($cache->get('ns', 'k'), '超过 TTL 后应过期');
        $this->assertSame(1, $cache->getStats()['expirations']);
    }
}
