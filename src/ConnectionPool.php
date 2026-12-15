<?php

declare(strict_types=1);

namespace Pbatis;

use Pbatis\Event\Event;
use Pbatis\Event\EventDispatcher;
use Pbatis\Orm\Exception\PbatisException;

/**
 * 数据库连接池。
 *
 * <p>管理 PDO 的借出与归还，提供容量上限、借出超时、空闲回收、最大生命周期、
 * 借出前健康检查与运行统计。</p>
 *
 * <p>两种模式：</p>
 * <ul>
 *   <li>常规模式（pool）：每个借用者独占一个 PDO，池满时等待至 borrowTimeout。</li>
 *   <li>共享单连接模式（shared）：所有借用者共享同一个 PDO，永不等待。
 *       用于 SQLite 内存库——多个 PDO 等于多个互不可见的数据库，必须复用同一连接。</li>
 * </ul>
 *
 * <p>单进程同步语义：适用于 FPM / CLI / 同步常驻进程；协程并行运行时建议每个
 * 协程持有独立 Engine。</p>
 */
final class ConnectionPool
{
    /** @var list<array{0: \PDO, 1: float}> 空闲连接及其入队时间 */
    private array $idle = [];

    /** @var array<int, \PDO> 借出中的连接（键为 spl_object_id） */
    private array $active = [];

    /** @var array<int, float> 各连接创建时间 */
    private array $createdAt = [];

    private ?\PDO $shared = null;
    private int $sharedRefs = 0;

    private int $created = 0;
    private int $borrowed = 0;
    private int $returned = 0;
    private int $discarded = 0;
    private int $timeouts = 0;
    private bool $closed = false;

    public function __construct(
        private \Closure $factory,
        private int $maxSize = 1,
        private int $minIdle = 0,
        private float $borrowTimeout = 30.0,
        private float $idleTimeout = 0.0,
        private float $maxLifetime = 0.0,
        private bool $validateOnBorrow = false,
        private bool $sharedSingle = false,
        private ?EventDispatcher $events = null,
    ) {
        if ($this->maxSize < 1) {
            $this->maxSize = 1;
        }
        if ($this->minIdle > $this->maxSize) {
            $this->minIdle = $this->maxSize;
        }
    }

    /** 借出连接。 */
    public function borrow(): \PDO
    {
        if ($this->closed) {
            throw PbatisException::invalidTransactionState('连接池已关闭');
        }
        if ($this->sharedSingle) {
            if ($this->shared === null) {
                $this->shared = ($this->factory)();
                $this->created++;
                $this->emit(Event::CONNECT, $this->shared);
                $this->emit(Event::FIRST_CONNECT, $this->shared);
            }
            $this->sharedRefs++;
            $this->borrowed++;
            $this->emit(Event::CHECKOUT, $this->shared);
            return $this->shared;
        }

        $deadline = microtime(true) + $this->borrowTimeout;
        while (true) {
            while ($this->idle !== []) {
                [$pdo, $idleSince] = array_pop($this->idle);
                $id = spl_object_id($pdo);
                if ($this->expired($id)
                    || ($this->idleTimeout > 0 && microtime(true) - $idleSince > $this->idleTimeout)
                    || ($this->validateOnBorrow && !$this->isAlive($pdo))) {
                    $this->discarded++;
                    $this->emit(Event::INVALIDATE, $pdo);
                    $this->destroy($pdo, $id);
                    continue;
                }
                $this->active[$id] = $pdo;
                $this->borrowed++;
                $this->emit(Event::CHECKOUT, $pdo);
                return $pdo;
            }

            if (count($this->active) < $this->maxSize) {
                $pdo = ($this->factory)();
                $id = spl_object_id($pdo);
                $this->createdAt[$id] = microtime(true);
                $this->created++;
                $this->active[$id] = $pdo;
                $this->borrowed++;
                $this->emit(Event::CONNECT, $pdo);
                if ($this->created === 1) {
                    $this->emit(Event::FIRST_CONNECT, $pdo);
                }
                $this->emit(Event::CHECKOUT, $pdo);
                return $pdo;
            }

            if (microtime(true) >= $deadline) {
                $this->timeouts++;
                throw PbatisException::poolTimeout($this->maxSize, $this->borrowTimeout);
            }
            usleep(1000);
        }
    }

    /** 归还连接（幂等：重复归还或非本池连接静默忽略）。 */
    public function release(\PDO $pdo): void
    {
        if ($this->sharedSingle) {
            if ($this->shared !== null && spl_object_id($pdo) === spl_object_id($this->shared)) {
                $this->sharedRefs = max(0, $this->sharedRefs - 1);
                $this->returned++;
            }
            return;
        }
        $id = spl_object_id($pdo);
        if (!isset($this->active[$id])) {
            return;
        }
        unset($this->active[$id]);
        $this->returned++;
        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (\Throwable) {
            }
            $this->emit(Event::RESET, $pdo);
        }
        if ($this->closed || $this->expired($id) || count($this->idle) >= $this->maxSize) {
            $this->discarded++;
            $this->emit(Event::INVALIDATE, $pdo);
            $this->destroy($pdo, $id);
            return;
        }
        $this->idle[] = [$pdo, microtime(true)];
        $this->emit(Event::CHECKIN, $pdo);
    }

    /** 连接损坏时丢弃（不归还），供调用方捕获 PDOException 后使用。 */
    public function discard(\PDO $pdo): void
    {
        if ($this->sharedSingle) {
            if ($this->shared !== null && spl_object_id($pdo) === spl_object_id($this->shared)) {
                $this->destroy($this->shared, spl_object_id($this->shared));
                $this->shared = null;
                $this->sharedRefs = 0;
                $this->discarded++;
            }
            return;
        }
        $id = spl_object_id($pdo);
        unset($this->active[$id]);
        foreach ($this->idle as $k => [$item, $_]) {
            if (spl_object_id($item) === $id) {
                unset($this->idle[$k]);
            }
        }
        $this->discarded++;
        $this->emit(Event::INVALIDATE, $pdo);
        $this->destroy($pdo, $id);
    }

    /** 关闭连接池，销毁全部连接。 */
    public function close(): void
    {
        $this->closed = true;
        if ($this->shared !== null) {
            $this->destroy($this->shared, spl_object_id($this->shared));
            $this->shared = null;
            $this->sharedRefs = 0;
        }
        foreach ($this->idle as [$pdo, $_]) {
            $this->destroy($pdo, spl_object_id($pdo));
        }
        $this->idle = [];
        foreach ($this->active as $pdo) {
            $this->destroy($pdo, spl_object_id($pdo));
        }
        $this->active = [];
        $this->createdAt = [];
    }

    /** 运行统计。 */
    public function stats(): array
    {
        if ($this->sharedSingle) {
            $size = $this->shared === null ? 0 : 1;
            return [
                'mode' => 'shared',
                'size' => $size,
                'active' => $this->sharedRefs,
                'idle' => $size === 0 ? 0 : ($this->sharedRefs === 0 ? 1 : 0),
                'max_size' => 1,
                'created' => $this->created,
                'borrowed' => $this->borrowed,
                'returned' => $this->returned,
                'discarded' => $this->discarded,
                'timeouts' => $this->timeouts,
                'closed' => $this->closed,
            ];
        }
        return [
            'mode' => 'pool',
            'size' => count($this->active) + count($this->idle),
            'active' => count($this->active),
            'idle' => count($this->idle),
            'max_size' => $this->maxSize,
            'min_idle' => $this->minIdle,
            'created' => $this->created,
            'borrowed' => $this->borrowed,
            'returned' => $this->returned,
            'discarded' => $this->discarded,
            'timeouts' => $this->timeouts,
            'closed' => $this->closed,
        ];
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** 连接是否超过最大生命周期。 */
    private function expired(int $id): bool
    {
        return $this->maxLifetime > 0
            && isset($this->createdAt[$id])
            && microtime(true) - $this->createdAt[$id] > $this->maxLifetime;
    }

    /** 借出前健康检查。 */
    private function isAlive(\PDO $pdo): bool
    {
        try {
            $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $pdo->query($driver === 'oci' ? 'SELECT 1 FROM DUAL' : 'SELECT 1')->closeCursor();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 真正销毁 PDO（清除所有内部引用触发析构）。 */
    private function destroy(\PDO $pdo, int $id): void
    {
        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (\Throwable) {
            }
        }
        unset($this->createdAt[$id]);
        $this->emit(Event::CLOSE, $pdo);
        $pdo = null;
    }

    /** 分发事件（无监听器时零开销）。 */
    private function emit(string $event, mixed ...$args): void
    {
        if ($this->events === null) {
            return;
        }
        $this->events->dispatch($event, $args);
    }
}
