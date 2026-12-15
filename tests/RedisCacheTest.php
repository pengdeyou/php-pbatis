<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Cache\JsonSerializer;
use Pbatis\Cache\PhpSerializer;
use Pbatis\Cache\RedisCache;
use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Redis 缓存测试实体。 */
#[Entity]
#[Table('redis_items')]
class RedisItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[Column('qty')]
    public ?int $qty = null;
}

/**
 * Redis 二级缓存测试。
 *
 * <p>Redis 不可用时自动跳过（可用 {@code HBATIS_IT_REDIS_URL} 指定地址）。</p>
 */
#[Group('integration')]
class RedisCacheTest extends TestCase
{
    private ?RedisCache $cache = null;

    protected function setUp(): void
    {
        $url = getenv('HBATIS_IT_REDIS_URL') ?: 'redis://127.0.0.1:6399';
        try {
            $this->cache = RedisCache::fromUrl($url, prefix: 'pbatis_test_' . getmypid());
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis 不可用：' . $e->getMessage());
        }
        $this->cache->clear();
    }

    protected function tearDown(): void
    {
        $this->cache?->clear();
    }

    public function testSetAndGet(): void
    {
        $this->cache->set('ns', 'k', ['id' => 1, 'name' => '甲']);
        $value = $this->cache->get('ns', 'k');
        $this->assertIsArray($value);
        $this->assertSame('甲', $value['name']);
    }

    public function testMissReturnsDefault(): void
    {
        $this->assertNull($this->cache->get('ns', 'nothing'));
        $this->assertSame('fallback', $this->cache->get('ns', 'nothing', 'fallback'));
    }

    public function testDeleteRemovesEntry(): void
    {
        $this->cache->set('ns', 'k', 'v');
        $this->cache->delete('ns', 'k');
        $this->assertNull($this->cache->get('ns', 'k'));
    }

    public function testClearOnlyAffectsGivenNamespace(): void
    {
        $this->cache->set('ns1', 'k', 'v1');
        $this->cache->set('ns2', 'k', 'v2');

        $this->cache->clear('ns1');
        $this->assertNull($this->cache->get('ns1', 'k'));
        $this->assertSame('v2', $this->cache->get('ns2', 'k'));

        $this->cache->clear();
        $this->assertNull($this->cache->get('ns2', 'k'));
    }

    public function testTtlExpires(): void
    {
        $this->cache->set('ns', 'k', 'v', 1);
        $this->assertSame('v', $this->cache->get('ns', 'k'));
        sleep(2);
        $this->assertNull($this->cache->get('ns', 'k'), '超过 TTL 后应过期');
    }

    public function testIsSharedAcrossInstances(): void
    {
        $url = getenv('HBATIS_IT_REDIS_URL') ?: 'redis://127.0.0.1:6399';
        $prefix = 'pbatis_shared_' . getmypid();
        $first = RedisCache::fromUrl($url, prefix: $prefix);
        $first->set('ns', 'k', ['v' => 1]);

        // 另一个实例（模拟另一个进程）能读到
        $second = RedisCache::fromUrl($url, prefix: $prefix);
        $value = $second->get('ns', 'k');
        $this->assertIsArray($value);
        $this->assertSame(1, $value['v']);

        $second->clear();
    }

    public function testStatsCountHitsAndMisses(): void
    {
        $this->cache->set('ns', 'k', 'v');
        $this->cache->get('ns', 'k');
        $this->cache->get('ns', 'missing');
        $stats = $this->cache->getStats();
        $this->assertSame(1, $stats['hits']);
        $this->assertSame(1, $stats['misses']);
    }

    public function testEngineUsesRedisCacheAcrossEngines(): void
    {
        $url = getenv('HBATIS_IT_REDIS_URL') ?: 'redis://127.0.0.1:6399';
        $prefix = 'pbatis_engine_' . getmypid();
        $cache = RedisCache::fromUrl($url, prefix: $prefix);
        $cache->clear();

        $registry = new MetadataRegistry();
        $registry->register(RedisItem::class);

        $makeFactory = static function () use ($registry, $cache): SessionFactory {
            $engine = new Engine('sqlite:///:memory:');
            $engine->setCache($cache);
            $factory = SessionFactory::builder()->engine($engine)->registry($registry)->build();
            $factory->createAll();
            return $factory;
        };

        $first = $makeFactory();
        $session = $first->openSession();
        $item = new RedisItem();
        $item->name = '甲';
        $item->qty = 1;
        $session->add($item);
        $session->commit();
        $session->close();

        // 写入会让该表缓存失效；用**新会话**再读一次把结果放进缓存
        // （同一会话内命中一级缓存就不会写二级缓存）
        $warmSession = $first->openSession();
        $warm = $warmSession->get(RedisItem::class, $item->id);
        $this->assertNotNull($warm);
        $warmSession->close();
        $first->getEngine()->dispose();

        // 换一个 Engine（模拟新进程），数据在另一个内存库里，但缓存应命中
        $second = $makeFactory();
        $reader = $second->openSession();
        $found = $reader->get(RedisItem::class, $item->id);
        $this->assertNotNull($found, '应命中 Redis 里的缓存');
        $this->assertSame('甲', $found->name);
        $reader->close();
        $second->getEngine()->dispose();

        $cache->clear();
    }

    public function testJsonSerializerRoundTrip(): void
    {
        $serializer = new JsonSerializer();
        $value = ['id' => 1, 'name' => '甲', 'qty' => 2, 'tags' => ['a', 'b']];
        $restored = $serializer->unserialize($serializer->serialize($value));
        $this->assertSame($value, $restored);
    }

    public function testJsonSerializerKeepsDateTime(): void
    {
        $serializer = new JsonSerializer();
        $now = new \DateTimeImmutable('2026-01-02 03:04:05');
        $restored = $serializer->unserialize($serializer->serialize(['at' => $now]));
        $this->assertInstanceOf(\DateTimeImmutable::class, $restored['at']);
        $this->assertSame('2026-01-02 03:04:05', $restored['at']->format('Y-m-d H:i:s'));
    }

    public function testPhpSerializerRoundTrip(): void
    {
        $serializer = new PhpSerializer();
        $value = ['id' => 1, 'at' => new \DateTimeImmutable('2026-01-02 03:04:05')];
        $restored = $serializer->unserialize($serializer->serialize($value));
        $this->assertSame(1, $restored['id']);
        $this->assertInstanceOf(\DateTimeImmutable::class, $restored['at']);
    }
}
