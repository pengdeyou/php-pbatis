<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Connection;
use Pbatis\Engine;
use Pbatis\Event\Event;
use Pbatis\Event\EventDispatcher;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Sql\CompiledStatement;
use PHPUnit\Framework\TestCase;

use function Pbatis\select;

/**
 * 事件系统测试：引擎级与连接池级钩子、SQL 改写、异常处理。
 */
class EventTest extends TestCase
{
    /** @var string[] */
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

    private function fileEngine(array $options = []): Engine
    {
        $file = tempnam(sys_get_temp_dir(), 'pbatis_event_') . '.sqlite';
        $this->tempFiles[] = $file;
        return new Engine('sqlite:///' . $file, $options);
    }

    /** 建一张带数据的表，返回可 select 的 Table。 */
    private function tableWithData(Engine $engine): \Pbatis\Schema\Table
    {
        $metadata = new \Pbatis\Schema\MetaData();
        $table = new \Pbatis\Schema\Table(
            't',
            $metadata,
            \Pbatis\Schema\Column::make('id', new \Pbatis\Types\IntegerType(), ['primary_key' => true]),
            \Pbatis\Schema\Column::make('name', new \Pbatis\Types\StringType(50)),
        );
        $metadata->createAll($engine);
        $engine->execute((new \Pbatis\Sql\Insert($table))->values([['id' => 1, 'name' => '张三']]));
        return $table;
    }

    public function testBeforeCursorExecuteFiresWithStatement(): void
    {
        $engine = $this->fileEngine();
        $table = $this->tableWithData($engine);
        $seen = [];
        $engine->on(Event::BEFORE_CURSOR_EXECUTE, function (Connection $conn, CompiledStatement $st) use (&$seen): void {
            $seen[] = $st->sql;
        });
        $engine->execute(select($table));
        $this->assertCount(1, $seen);
        $this->assertStringContainsString('SELECT', $seen[0]);
        $engine->dispose();
    }

    public function testBeforeCursorExecuteCanRewriteSql(): void
    {
        $engine = $this->fileEngine();
        $table = $this->tableWithData($engine);
        $engine->on(Event::BEFORE_CURSOR_EXECUTE, function (): string {
            return 'SELECT 42 AS answer';
        });
        $result = $engine->execute(select($table));
        $this->assertSame(42, (int) $result->scalar());
        $engine->dispose();
    }

    public function testAfterCursorExecuteReceivesResult(): void
    {
        $engine = $this->fileEngine();
        $table = $this->tableWithData($engine);
        $rows = null;
        $engine->on(Event::AFTER_CURSOR_EXECUTE, function (Connection $conn, CompiledStatement $st, \Pbatis\Result $r) use (&$rows): void {
            $rows = $r->all();
        });
        $engine->execute(select($table));
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $engine->dispose();
    }

    public function testHandleErrorFiresOnFailure(): void
    {
        $engine = $this->fileEngine();
        $caught = null;
        $engine->on(Event::HANDLE_ERROR, function (Connection $conn, CompiledStatement $st, \Throwable $e) use (&$caught): void {
            $caught = $e;
        });
        try {
            $engine->execute(select(new \Pbatis\Schema\Table('no_such_table', new \Pbatis\Schema\MetaData())));
            $this->fail('应抛出数据库错误');
        } catch (PbatisException) {
            // 预期
        }
        $this->assertInstanceOf(\PDOException::class, $caught);
        $engine->dispose();
    }

    public function testTransactionEventsFire(): void
    {
        $engine = $this->fileEngine();
        $events = [];
        foreach ([Event::BEGIN, Event::COMMIT, Event::ROLLBACK] as $name) {
            $engine->on($name, function () use (&$events, $name): void {
                $events[] = $name;
            });
        }
        $connection = $engine->connect();
        $connection->begin();
        $connection->commit();
        $connection->begin();
        $connection->rollback();
        $connection->close();

        $this->assertSame(
            [Event::BEGIN, Event::COMMIT, Event::BEGIN, Event::ROLLBACK],
            $events
        );
        $engine->dispose();
    }

    public function testEngineConnectFires(): void
    {
        $engine = $this->fileEngine();
        $count = 0;
        $engine->on(Event::ENGINE_CONNECT, function (Connection $conn) use (&$count): void {
            $count++;
        });
        $engine->connect()->close();
        $this->assertSame(1, $count);
        $engine->dispose();
    }

    public function testPoolEventsFire(): void
    {
        $engine = $this->fileEngine(['pool_size' => 2]);
        $seen = [];
        foreach ([Event::CONNECT, Event::FIRST_CONNECT, Event::CHECKOUT, Event::CHECKIN, Event::CLOSE] as $name) {
            $engine->on($name, function () use (&$seen, $name): void {
                $seen[] = $name;
            });
        }
        $connection = $engine->connect();
        $connection->close();
        $engine->dispose();

        $this->assertContains(Event::CONNECT, $seen);
        $this->assertContains(Event::FIRST_CONNECT, $seen);
        $this->assertContains(Event::CHECKOUT, $seen);
        $this->assertContains(Event::CHECKIN, $seen);
        $this->assertContains(Event::CLOSE, $seen);
    }

    public function testInvalidateEventFiresOnDiscard(): void
    {
        $engine = $this->fileEngine(['pool_size' => 1]);
        $invalidated = false;
        $engine->on(Event::INVALIDATE, function () use (&$invalidated): void {
            $invalidated = true;
        });
        $connection = $engine->connect();
        $connection->discard();
        $this->assertTrue($invalidated);
        $engine->dispose();
    }

    public function testUnknownEventNameIsRejected(): void
    {
        $engine = $this->fileEngine();
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('未知事件名');
        $engine->on('not_an_event', function (): void {});
        $engine->dispose();
    }

    public function testListenerCanBeRemoved(): void
    {
        $engine = $this->fileEngine();
        $count = 0;
        $listener = function () use (&$count): void {
            $count++;
        };
        $engine->on(Event::ENGINE_CONNECT, $listener);
        $engine->connect()->close();
        $this->assertSame(1, $count);

        $engine->off(Event::ENGINE_CONNECT, $listener);
        $engine->connect()->close();
        $this->assertSame(1, $count, '移除监听器后不应再触发');
        $engine->dispose();
    }

    public function testSafeListenerDoesNotBreakDispatch(): void
    {
        $engine = $this->fileEngine();
        $reached = false;
        $engine->onSafe(Event::ENGINE_CONNECT, function (): void {
            throw new \RuntimeException('监听器内部错误');
        });
        $engine->on(Event::ENGINE_CONNECT, function () use (&$reached): void {
            $reached = true;
        });
        $engine->connect()->close();
        $this->assertTrue($reached, '安全监听器抛错不应中断后续监听器');
        $engine->dispose();
    }

    public function testUnsafeListenerErrorPropagates(): void
    {
        $engine = $this->fileEngine();
        $engine->on(Event::ENGINE_CONNECT, function (): void {
            throw new \RuntimeException('监听器内部错误');
        });
        try {
            $engine->connect();
            $this->fail('监听器异常应向上抛出');
        } catch (\RuntimeException $e) {
            $this->assertSame('监听器内部错误', $e->getMessage());
        }
        $engine->dispose();
    }

    public function testDispatcherDirectUsage(): void
    {
        $dispatcher = new EventDispatcher();
        $this->assertFalse($dispatcher->has('x'));
        $dispatcher->listen('x', fn (int $v): int => $v * 2);
        $this->assertTrue($dispatcher->has('x'));
        $this->assertSame(1, $dispatcher->count('x'));
        $this->assertSame([4], $dispatcher->dispatch('x', [2]));
        $this->assertSame(4, $dispatcher->dispatchFirst('x', [2]));

        $dispatcher->remove('x');
        $this->assertFalse($dispatcher->has('x'));
        $this->assertSame([], $dispatcher->dispatch('x', [2]));
    }
}
