<?php

declare(strict_types=1);

namespace Pbatis\Cache;

/**
 * JSON 序列化器（默认实现）。
 *
 * <p>JSON 可读、跨语言通用；代价是只能还原 JSON 能表达的类型。
 * 为了不丢失 {@see \DateTimeInterface}，这类值会带类型标记编码，
 * 还原时恢复成 {@see \DateTimeImmutable}。</p>
 */
final class JsonSerializer implements CacheSerializer
{
    /** 类型标记前缀（带下划线的键不会被当成普通列名）。 */
    private const TYPE_MARKER = '__pbatis_type';

    public function serialize(mixed $value): string
    {
        return json_encode(
            $this->encode($value),
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
        ) ?: 'null';
    }

    public function unserialize(string $payload): mixed
    {
        $decoded = json_decode($payload, true);
        if ($decoded === null && trim($payload) !== 'null') {
            return null;
        }
        return $this->decode($decoded);
    }

    /** 编码：把 DateTime 换成带标记的结构。 */
    private function encode(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return [
                self::TYPE_MARKER => 'datetime',
                'value' => $value->format('Y-m-d H:i:s.u'),
            ];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = $this->encode($item);
            }
            return $result;
        }
        if (is_object($value) && !$value instanceof \JsonSerializable) {
            return [
                self::TYPE_MARKER => 'object',
                'class' => $value::class,
                'value' => json_decode(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}', true),
            ];
        }
        return $value;
    }

    /** 解码：还原带标记的值。 */
    private function decode(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (isset($value[self::TYPE_MARKER])) {
            $marker = $value[self::TYPE_MARKER];
            if ($marker === 'datetime') {
                $raw = (string) ($value['value'] ?? '');
                try {
                    return new \DateTimeImmutable($raw);
                } catch (\Exception) {
                    return $raw;
                }
            }
            if ($marker === 'object') {
                $class = (string) ($value['class'] ?? '');
                $payload = is_array($value['value'] ?? null) ? $value['value'] : [];
                if ($class !== '' && class_exists($class)) {
                    try {
                        $object = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
                        foreach ($payload as $key => $item) {
                            if (property_exists($object, (string) $key)) {
                                $object->{$key} = $item;
                            }
                        }
                        return $object;
                    } catch (\Throwable) {
                        return $payload;
                    }
                }
                return $payload;
            }
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = $this->decode($item);
        }
        return $result;
    }
}
