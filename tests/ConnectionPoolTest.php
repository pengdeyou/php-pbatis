<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Connection;
use Pbatis\ConnectionPool;
use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;
use PHPUnit\Framework\TestCase;

/**
 * 连接池测试：借出/归还复用、容量上限、借出超时、共享单连接、统计与生命周期。
 */
class ConnectionPoolTest extends TestCase
{
    /** @var string[] 测试产生的临时文件 */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    /** 文件型 SQLite 引擎（真池模式，可持有多个不同 PDO）。 */
    private function fileEngine(array $options = []): Engine
    {
        $file = tempnam(sys_get_temp_dir(), 'pbatis_pool_') . '.sqlite';
        $this->tempFiles[] = $file;
        return new Engine('sqlite:///' . $file, $options);
    }

    public function testPoolModeHasDistinctConnectionsUpToMaxSize(): void
    {
        $engine = $this->fileEngine(['pool_size' => 2]);
        $c1 = $engine->connect();
        $c2 = $engine->connect();
        $this->assertNotSame($c1->pdo(), $c2->pdo(), '池模式下并发借出应拿到不同 PDO');

        $stats = $engine->poolStats();
        $this->assertSame('pool', $stats['mode']);
        $this->assertSame(2, $stats['active']);
        $this->assertSame(2, $stats['size']);

        $c1->close();
        $c2->close();
        $engine->dispose();
    }

    public function testReturnedConnectionIsReused(): void
    {
        $engine = $this->fileEngine(['pool_size' => 2]);
        $c1 = $engine->connect();
        $pdo = $c1->pdo();
        $c1->close();

        $c2 = $engine->connect();
        $this->assertSame($pdo, $c2->pdo(), '归还后再次借出应复用同一 PDO');
        $stats = $engine->poolStats();
        $this->assertSame(1, $stats['created']);
        $this->assertSame(2, $stats['borrowed']);
        $this->assertSame(1, $stats['returned']);

        $c2->close();
        $engine->dispose();
    }

    public function testBorrowTimesOutWhenPoolExhausted(): void
    {
        $engine = $this->fileEngine(['pool_size' => 1, 'borrow_timeout' => 0.05]);
        $c1 = $engine->connect();
        try {
            $engine->connect();
            $this->fail('池耗尽时应抛出超时异常');
        } catch (PbatisException $e) {
            $this->assertStringContainsString('连接池已耗尽', $e->getMessage());
        }
        $this->assertSame(1, $engine->poolStats()['timeouts']);
        $c1->close();

        // 归还后可再次借出
        $c2 = $engine->connect();
        $this->assertSame($c1->pdo(), $c2->pdo());
        $c2->close();
        $engine->dispose();
    }

    public function testCloseIsIdempotent(): void
    {
        $engine = $this->fileEngine(['pool_size' => 2]);
        $c = $engine->connect();
        $c->close();
        $c->close(); // 幂等，不应重复归还
        $this->assertTrue($c->isClosed());
        $this->assertSame(0, $engine->poolStats()['active']);
        $this->assertSame(1, $engine->poolStats()['idle']);
        $engine->dispose();
    }

    public function testUncommittedTransactionRolledBackOnReturn(): void
    {
        $engine = $this->fileEngine(['pool_size' => 1]);
        $c1 = $engine->connect();
        $c1->pdo()->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $c1->begin();
        $c1->pdo()->exec('INSERT INTO t (id) VALUES (1)');
        $c1->close(); // 未提交 → 归还时自动回滚

        $c2 = $engine->connect();
        $count = (int) $c2->pdo()->query('SELECT COUNT(*) FROM t')->fetchColumn();
        $this->assertSame(0, $count, '归还连接应回滚未提交事务');
        $c2->close();
        $engine->dispose();
    }

    public function testDiscardDoesNotReturnBrokenConnection(): void
    {
        $engine = $this->fileEngine(['pool_size' => 1]);
        $c1 = $engine->connect();
        $broken = $c1->pdo();
        $c1->discard();
        $this->assertTrue($c1->isClosed());

        $stats = $engine->poolStats();
        $this->assertSame(1, $stats['discarded']);
        $this->assertSame(0, $stats['idle']);

        $c2 = $engine->connect();
        $this->assertNotSame($broken, $c2->pdo(), '丢弃后应建立新连接');
        $c2->close();
        $engine->dispose();
    }

    public function testDisposeClosesPoolAndBorrowAfterIsRejected(): void
    {
        $engine = $this->fileEngine(['pool_size' => 2]);
        $engine->connect()->close();
        $engine->dispose();
        $this->assertTrue($engine->poolStats()['closed']);

        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('连接池已关闭');
        $engine->connect();
    }

    public function testInMemorySqliteUsesSharedSingleConnection(): void
    {
        $engine = new Engine('sqlite:///:memory:');
        $c1 = $engine->connect();
        $c2 = $engine->connect();
        $this->assertSame($c1->pdo(), $c2->pdo(), '内存 SQLite 必须共享同一 PDO');

        $stats = $engine->poolStats();
        $this->assertSame('shared', $stats['mode']);
        $this->assertSame(2, $stats['active']);
        $this->assertSame(1, $stats['created']);

        $c1->close();
        $c2->close();
        $engine->dispose();
    }

    public function testSharedConnectionDoesNotBlockOnNestedBorrow(): void
    {
        $engine = new Engine('sqlite:///:memory:', ['pool_size' => 1]);
        // 即便 pool_size=1，共享模式下嵌套借出也不阻塞
        $connections = [];
        for ($i = 0; $i < 4; $i++) {
            $connections[] = $engine->connect();
        }
        $this->assertCount(4, $connections);
        foreach ($connections as $c) {
            $c->close();
        }
        $engine->dispose();
    }

    public function testMaxLifetimeForcesRecreation(): void
    {
        $engine = $this->fileEngine(['pool_size' => 1, 'max_lifetime' => 0.03]);
        $c1 = $engine->connect();
        $pdo = $c1->pdo();
        $c1->close();
        usleep(50000); // 超过最大生命周期

        $c2 = $engine->connect();
        $this->assertNotSame($pdo, $c2->pdo(), '超过最大生命周期的连接应被丢弃重建');
        $this->assertSame(1, $engine->poolStats()['discarded']);
        $c2->close();
        $engine->dispose();
    }

    public function testValidateOnBorrowReplacesDeadConnection(): void
    {
        $calls = 0;
        $pool = new ConnectionPool(
            factory: function () use (&$calls): \PDO {
                $calls++;
                if ($calls === 1) {
                    // 首个连接：query 恒抛异常，模拟已失效的连接
                    return new class ('sqlite::memory:') extends \PDO {
                        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
                        {
                            throw new \PDOException('模拟死连接');
                        }
                    };
                }
                return new \PDO('sqlite::memory:');
            },
            maxSize: 1,
            validateOnBorrow: true,
        );

        $dead = $pool->borrow();   // 借出时不校验，拿到死连接
        $pool->release($dead);     // 归还进空闲队列
        $alive = $pool->borrow();  // 借出时校验失败 → 丢弃重建

        $this->assertInstanceOf(\PDO::class, $alive);
        $this->assertSame(2, $calls, '死连接应被新连接替换');
        $this->assertSame(1, $pool->stats()['discarded']);
        $pool->release($alive);
        $pool->close();
    }

    public function testDefaultPoolSizeIsGreaterThanOne(): void
    {
        $engine = $this->fileEngine();
        $this->assertGreaterThanOrEqual(2, $engine->poolStats()['max_size']);
        $engine->dispose();
    }
}
