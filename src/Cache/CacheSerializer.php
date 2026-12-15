<?php

declare(strict_types=1);

namespace Pbatis\Cache;

/**
 * 缓存值序列化器（SPI）。
 *
 * <p>外部缓存（Redis / Memcached）只能存字符串，缓存值要经过本接口编码。
 * 默认用 {@see JsonSerializer}；若需要保留任意 PHP 值，可换成
 * {@see PhpSerializer}。</p>
 */
interface CacheSerializer
{
    /** 把缓存值编码成字符串。 */
    public function serialize(mixed $value): string;

    /** 把字符串还原成缓存值。 */
    public function unserialize(string $payload): mixed;
}
