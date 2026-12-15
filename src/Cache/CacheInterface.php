<?php

declare(strict_types=1);

namespace Pbatis\Cache;

/**
 * 二级缓存后端。
 *
 * <p>二级缓存跨会话共享，缓存的是<strong>查询结果原始行</strong>而不是实体对象，
 * 命中后由 ORM 重新组装实体，避免多个会话共享同一个可变对象。</p>
 *
 * <p>命名空间（namespace）用于失效：写入某张表后整表清理该命名空间。</p>
 *
 * <p>实现方可替换为 Redis / Memcached 等外部缓存，只要实现本接口即可。</p>
 */
interface CacheInterface
{
    /**
     * 读取缓存值。
     *
     * @param string $namespace 命名空间（通常是物理表名）
     * @param string $key 命名空间内的键
     * @param mixed $default 未命中时的返回值
     */
    public function get(string $namespace, string $key, mixed $default = null): mixed;

    /**
     * 写入缓存值。
     *
     * @param string $namespace 命名空间（通常是物理表名）
     * @param string $key 命名空间内的键
     * @param mixed $value 缓存值
     * @param int|null $ttl 存活秒数，null 表示不过期
     */
    public function set(string $namespace, string $key, mixed $value, ?int $ttl = null): void;

    /** 删除单个缓存项。 */
    public function delete(string $namespace, string $key): void;

    /**
     * 清理命名空间。
     *
     * @param string|null $namespace 命名空间；null 表示清空全部
     */
    public function clear(?string $namespace = null): void;

    /** 统计信息（命中数、条目数等）。 */
    public function getStats(): array;
}
