<?php

declare(strict_types=1);

namespace Pbatis\Cache;

/**
 * PHP 原生序列化器。
 *
 * <p>能无损保存任意 PHP 值（含闭包以外的资源除外），但结果不可读、
 * 不能跨语言读取。适合「只在本进程组内共享缓存」的场景。</p>
 */
final class PhpSerializer implements CacheSerializer
{
    public function serialize(mixed $value): string
    {
        return serialize($value);
    }

    public function unserialize(string $payload): mixed
    {
        $value = @unserialize($payload);
        return $value === false && $payload !== serialize(false) ? null : $value;
    }
}
