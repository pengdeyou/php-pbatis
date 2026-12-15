<?php

declare(strict_types=1);

namespace Pbatis\Cache;

use Pbatis\Orm\Exception\PbatisException;

/**
 * Redis 二级缓存实现。
 *
 * <p>把二级缓存放到 Redis，跨进程 / 跨机器共享，适合 PHP-FPM 这类
 * 每请求独立进程的部署方式。</p>
 *
 * <pre>{@code
 * $cache = RedisCache::fromUrl('redis://127.0.0.1:6379', prefix: 'pbatis');
 * $engine->setCache($cache);
 * }</pre>
 *
 * <p>键规则：{@code {prefix}:{namespace}:{key}}，失效时按前缀用 SCAN 扫描删除
 * （Redis 不支持按前缀批量删）。</p>
 *
 * <p>依赖 phpredis 扩展（{@code ext-redis}）；未安装时构造会直接报错，
 * 不会让整个 ORM 不可用。</p>
 */
final class RedisCache implements CacheInterface
{
    private \Redis $redis;
    private CacheSerializer $serializer;
    private int $hits = 0;
    private int $misses = 0;
    private int $errors = 0;

    public function __construct(
        \Redis $redis,
        private string $prefix = 'pbatis',
        ?CacheSerializer $serializer = null,
        private int $defaultTtl = 0,
    ) {
        $this->redis = $redis;
        $this->serializer = $serializer ?? new JsonSerializer();
    }

    /**
     * 从 URL 构造（{@code redis://[:password@]host:port[/db]}）。
     */
    public static function fromUrl(
        string $url,
        string $prefix = 'pbatis',
        ?CacheSerializer $serializer = null,
        int $defaultTtl = 0,
    ): self {
        if (!class_exists(\Redis::class)) {
            throw PbatisException::argumentError(
                'Redis 缓存需要 phpredis 扩展（ext-redis），当前环境未安装');
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            throw PbatisException::argumentError('无法解析 Redis URL：' . $url);
        }
        $redis = new \Redis();
        $host = $parts['host'] ?? '127.0.0.1';
        $port = (int) ($parts['port'] ?? 6379);
        $db = isset($parts['path']) ? (int) ltrim($parts['path'], '/') : 0;
        $password = isset($parts['pass']) ? urldecode($parts['pass']) : null;
        $username = isset($parts['user']) ? urldecode($parts['user']) : null;

        try {
            if ($password !== null && $username !== null) {
                $redis->connect($host, $port);
                $redis->auth([$username, $password]);
            } elseif ($password !== null) {
                $redis->connect($host, $port);
                $redis->auth($password);
            } else {
                $redis->connect($host, $port);
            }
            if ($db > 0) {
                $redis->select($db);
            }
        } catch (\RedisException $e) {
            throw PbatisException::databaseError('连接 Redis 失败：' . $url, $e);
        }
        return new self($redis, $prefix, $serializer, $defaultTtl);
    }

    public function get(string $namespace, string $key, mixed $default = null): mixed
    {
        try {
            $payload = $this->redis->get($this->full_key($namespace, $key));
        } catch (\RedisException) {
            $this->errors++;
            return $default;
        }
        if ($payload === false) {
            $this->misses++;
            return $default;
        }
        $this->hits++;
        return $this->serializer->unserialize((string) $payload);
    }

    public function set(string $namespace, string $key, mixed $value, ?int $ttl = null): void
    {
        $ttl = $ttl ?? $this->defaultTtl;
        $payload = $this->serializer->serialize($value);
        $fullKey = $this->full_key($namespace, $key);
        try {
            if ($ttl > 0) {
                $this->redis->setex($fullKey, $ttl, $payload);
                return;
            }
            $this->redis->set($fullKey, $payload);
        } catch (\RedisException) {
            // 缓存写失败不应影响业务
            $this->errors++;
        }
    }

    public function delete(string $namespace, string $key): void
    {
        try {
            $this->redis->del($this->full_key($namespace, $key));
        } catch (\RedisException) {
            $this->errors++;
        }
    }

    public function clear(?string $namespace = null): void
    {
        $pattern = $namespace === null
            ? $this->prefix . ':*'
            : $this->prefix . ':' . $namespace . ':*';
        $this->delete_by_pattern($pattern);
    }

    public function getStats(): array
    {
        $entries = null;
        try {
            $entries = (int) $this->redis->dbSize();
        } catch (\RedisException) {
            $this->errors++;
        }
        return [
            'entries' => $entries,
            'hits' => $this->hits,
            'misses' => $this->misses,
            'errors' => $this->errors,
            'prefix' => $this->prefix,
        ];
    }

    /** 底层 Redis 客户端。 */
    public function redis(): \Redis
    {
        return $this->redis;
    }

    /** 完整键。 */
    private function full_key(string $namespace, string $key): string
    {
        return $this->prefix . ':' . $namespace . ':' . $key;
    }

    /** 按前缀扫描并删除（Redis 不支持按前缀批量删）。 */
    private function delete_by_pattern(string $pattern): void
    {
        try {
            $iterator = null;
            while (($keys = $this->redis->scan($iterator, $pattern, 200)) !== false) {
                if ($keys === []) {
                    continue;
                }
                $this->redis->del($keys);
            }
        } catch (\RedisException) {
            $this->errors++;
        }
    }
}
