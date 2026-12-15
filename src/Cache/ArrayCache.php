<?php

declare(strict_types=1);

namespace Pbatis\Cache;

/**
 * 进程内二级缓存实现（LRU + TTL）。
 *
 * <p>单进程 PHP 场景下的默认实现；需要跨进程共享时替换为 Redis 等外部后端
 * （实现 {@see CacheInterface} 即可）。</p>
 *
 * <pre>{@code
 * $cache = new ArrayCache(maxEntries: 2000, defaultTtl: 60);
 * $engine->setCache($cache);
 * }</pre>
 */
final class ArrayCache implements CacheInterface
{
    /** @var array<string, array<string, array{value: mixed, expires: float, used: int}>> */
    private array $entries = [];

    private int $sequence = 0;
    private int $hits = 0;
    private int $misses = 0;
    private int $evictions = 0;
    private int $expirations = 0;

    /**
     * @param int $maxEntries 最大条目数，超出按 LRU 淘汰
     * @param int $defaultTtl 默认存活秒数，0 表示不过期
     */
    public function __construct(
        private int $maxEntries = 1024,
        private int $defaultTtl = 0,
    ) {
    }

    public function get(string $namespace, string $key, mixed $default = null): mixed
    {
        $entry = $this->entries[$namespace][$key] ?? null;
        if ($entry === null) {
            $this->misses++;
            return $default;
        }
        if ($entry['expires'] > 0 && $entry['expires'] <= microtime(true)) {
            unset($this->entries[$namespace][$key]);
            if (($this->entries[$namespace] ?? []) === []) {
                unset($this->entries[$namespace]);
            }
            $this->expirations++;
            $this->misses++;
            return $default;
        }
        $this->hits++;
        $entry['used'] = ++$this->sequence;
        $this->entries[$namespace][$key] = $entry;
        return $entry['value'];
    }

    public function set(string $namespace, string $key, mixed $value, ?int $ttl = null): void
    {
        $ttl = $ttl ?? $this->defaultTtl;
        $this->entries[$namespace][$key] = [
            'value' => $value,
            'expires' => $ttl > 0 ? microtime(true) + $ttl : 0.0,
            'used' => ++$this->sequence,
        ];
        $this->evict_if_needed();
    }

    public function delete(string $namespace, string $key): void
    {
        unset($this->entries[$namespace][$key]);
        if (($this->entries[$namespace] ?? []) === []) {
            unset($this->entries[$namespace]);
        }
    }

    public function clear(?string $namespace = null): void
    {
        if ($namespace === null) {
            $this->entries = [];
            return;
        }
        unset($this->entries[$namespace]);
    }

    public function getStats(): array
    {
        $count = 0;
        foreach ($this->entries as $items) {
            $count += count($items);
        }
        return [
            'entries' => $count,
            'namespaces' => count($this->entries),
            'hits' => $this->hits,
            'misses' => $this->misses,
            'evictions' => $this->evictions,
            'expirations' => $this->expirations,
            'max_entries' => $this->maxEntries,
        ];
    }

    /** 超出容量时淘汰最久未使用的条目。 */
    private function evict_if_needed(): void
    {
        if ($this->maxEntries <= 0) {
            return;
        }
        while ($this->count_entries() > $this->maxEntries) {
            $oldestNamespace = null;
            $oldestKey = null;
            $oldestUsed = PHP_INT_MAX;
            foreach ($this->entries as $namespace => $items) {
                foreach ($items as $key => $entry) {
                    if ($entry['used'] < $oldestUsed) {
                        $oldestUsed = $entry['used'];
                        $oldestNamespace = $namespace;
                        $oldestKey = $key;
                    }
                }
            }
            if ($oldestNamespace === null || $oldestKey === null) {
                return;
            }
            unset($this->entries[$oldestNamespace][$oldestKey]);
            if (($this->entries[$oldestNamespace] ?? []) === []) {
                unset($this->entries[$oldestNamespace]);
            }
            $this->evictions++;
        }
    }

    private function count_entries(): int
    {
        $count = 0;
        foreach ($this->entries as $items) {
            $count += count($items);
        }
        return $count;
    }
}
