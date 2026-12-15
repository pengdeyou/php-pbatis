<?php

declare(strict_types=1);

namespace Pbatis\Ext;

/**
 * 雪花 ID 生成器（分布式唯一 ID）。
 *
 * <p>结构：1 位符号 + 41 位毫秒时间戳 + 5 位数据中心 + 5 位机器 + 12 位序列号。</p>
 *
 * <pre>{@code
 * $snowflake = new Snowflake(workerId: 1, datacenterId: 1);
 * $entity->id = $snowflake->nextId();
 * }</pre>
 */
class Snowflake
{
    /** 起始时间戳（毫秒）：2020-01-01 00:00:00 UTC。 */
    public const DEFAULT_EPOCH = 1577836800000;

    private const WORKER_ID_BITS = 5;
    private const DATACENTER_ID_BITS = 5;
    private const SEQUENCE_BITS = 12;

    private const MAX_WORKER_ID = (1 << self::WORKER_ID_BITS) - 1;
    private const MAX_DATACENTER_ID = (1 << self::DATACENTER_ID_BITS) - 1;
    private const SEQUENCE_MASK = (1 << self::SEQUENCE_BITS) - 1;
    private const WORKER_ID_SHIFT = self::SEQUENCE_BITS;
    private const DATACENTER_ID_SHIFT = self::SEQUENCE_BITS + self::WORKER_ID_BITS;
    private const TIMESTAMP_SHIFT = self::SEQUENCE_BITS + self::WORKER_ID_BITS + self::DATACENTER_ID_BITS;

    private int $lastTimestamp = -1;
    private int $sequence = 0;

    public function __construct(
        private int $workerId = 0,
        private int $datacenterId = 0,
        private int $epoch = self::DEFAULT_EPOCH,
    ) {
        if ($workerId < 0 || $workerId > self::MAX_WORKER_ID) {
            throw new \InvalidArgumentException('workerId 必须在 0 ~ ' . self::MAX_WORKER_ID . ' 之间');
        }
        if ($datacenterId < 0 || $datacenterId > self::MAX_DATACENTER_ID) {
            throw new \InvalidArgumentException('datacenterId 必须在 0 ~ ' . self::MAX_DATACENTER_ID . ' 之间');
        }
    }

    /** 生成下一个 ID。 */
    public function nextId(): int
    {
        $timestamp = $this->now();

        if ($timestamp < $this->lastTimestamp) {
            // 时钟回拨：等待追平（最多 5ms），避免 ID 重复
            $offset = $this->lastTimestamp - $timestamp;
            if ($offset > 5) {
                throw new \RuntimeException('检测到时钟回拨 ' . $offset . 'ms，拒绝生成重复 ID');
            }
            usleep($offset * 1000);
            $timestamp = $this->now();
        }

        if ($timestamp === $this->lastTimestamp) {
            $this->sequence = ($this->sequence + 1) & self::SEQUENCE_MASK;
            if ($this->sequence === 0) {
                // 同一毫秒内序列耗尽，等到下一毫秒
                do {
                    $timestamp = $this->now();
                } while ($timestamp <= $this->lastTimestamp);
            }
        } else {
            $this->sequence = 0;
        }
        $this->lastTimestamp = $timestamp;

        return (($timestamp - $this->epoch) << self::TIMESTAMP_SHIFT)
            | ($this->datacenterId << self::DATACENTER_ID_SHIFT)
            | ($this->workerId << self::WORKER_ID_SHIFT)
            | $this->sequence;
    }

    /** 当前时间戳（毫秒）。 */
    private function now(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /** 解析 ID 中的时间戳。 */
    public function timestampOf(int $id): int
    {
        return ($id >> self::TIMESTAMP_SHIFT) + $this->epoch;
    }
}
