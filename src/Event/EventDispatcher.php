<?php

declare(strict_types=1);

namespace Pbatis\Event;

use Pbatis\Orm\Exception\PbatisException;

/**
 * 事件分发器：按事件名注册监听器并分发。
 *
 * <p>对应 PyBatis 的 {@code event.listen(target, "event_name", fn)}。监听器按注册
 * 顺序依次调用；某个监听器抛出的异常会中断分发并向上抛出（除非使用
 * {@see EventDispatcher::listenSafe()} 注册的安全监听器）。</p>
 *
 * <p>事件名常量见 {@see Event}。</p>
 */
final class EventDispatcher
{
    /** @var array<string, list<array{callable, bool}>> 事件名 → 监听器列表 */
    private array $listeners = [];

    /**
     * 注册监听器。
     *
     * @param callable $listener 监听器
     * @param bool $safe 是否吞掉监听器异常（记入错误列表，不中断分发）
     */
    public function listen(string $event, callable $listener, bool $safe = false): self
    {
        $this->listeners[$event][] = [$listener, $safe];
        return $this;
    }

    /** 注册安全监听器（异常被吞掉并记录，不影响后续监听器）。 */
    public function listenSafe(string $event, callable $listener): self
    {
        return $this->listen($event, $listener, true);
    }

    /**
     * 移除监听器。
     *
     * @param callable|null $listener 指定监听器；传 null 移除该事件全部监听器
     */
    public function remove(string $event, ?callable $listener = null): self
    {
        if (!isset($this->listeners[$event])) {
            return $this;
        }
        if ($listener === null) {
            unset($this->listeners[$event]);
            return $this;
        }
        foreach ($this->listeners[$event] as $index => [$registered, $_]) {
            if ($registered === $listener) {
                unset($this->listeners[$event][$index]);
            }
        }
        $this->listeners[$event] = array_values($this->listeners[$event]);
        return $this;
    }

    /** 移除全部监听器。 */
    public function removeAll(): self
    {
        $this->listeners = [];
        return $this;
    }

    /** 该事件是否有监听器。 */
    public function has(string $event): bool
    {
        return !empty($this->listeners[$event]);
    }

    /** 该事件的监听器数量。 */
    public function count(string $event): int
    {
        return count($this->listeners[$event] ?? []);
    }

    /**
     * 分发事件。
     *
     * @param array<int, mixed> $args 监听器参数
     * @return array<int, mixed> 各监听器的返回值
     */
    public function dispatch(string $event, array $args = []): array
    {
        if (empty($this->listeners[$event])) {
            return [];
        }
        $results = [];
        foreach ($this->listeners[$event] as [$listener, $safe]) {
            try {
                $results[] = $listener(...$args);
            } catch (\Throwable $e) {
                if (!$safe) {
                    throw $e;
                }
            }
        }
        return $results;
    }

    /**
     * 分发事件并收集第一个非 null 的返回值。
     *
     * <p>用于 {@code before_cursor_execute} 这类「可改写 SQL」的钩子：监听器返回
     * 字符串即视为改写后的 SQL。</p>
     *
     * @param array<int, mixed> $args 监听器参数
     */
    public function dispatchFirst(string $event, array $args = []): mixed
    {
        foreach ($this->dispatch($event, $args) as $result) {
            if ($result !== null) {
                return $result;
            }
        }
        return null;
    }

    /** 校验事件名是否已注册（拼写错误时给出清晰提示）。 */
    public function assertKnown(array $known, string $event): void
    {
        if (!in_array($event, $known, true)) {
            throw PbatisException::argumentError(
                '未知事件名：' . $event . '（可用事件：' . implode(' / ', $known) . '）'
            );
        }
    }
}
