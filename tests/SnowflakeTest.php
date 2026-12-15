<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Ext\Snowflake;
use PHPUnit\Framework\TestCase;

/** 雪花 ID 生成器测试。 */
class SnowflakeTest extends TestCase
{
    public function testIdsAreUniqueAndMonotonic(): void
    {
        $snowflake = new Snowflake(workerId: 1, datacenterId: 1);
        $ids = [];
        for ($i = 0; $i < 5000; $i++) {
            $ids[] = $snowflake->nextId();
        }
        $this->assertCount(5000, array_unique($ids));
        $this->assertGreaterThan($ids[0], $ids[4999]);
    }

    public function testDifferentWorkersProduceDifferentIds(): void
    {
        $a = new Snowflake(workerId: 1);
        $b = new Snowflake(workerId: 2);
        $this->assertNotSame($a->nextId(), $b->nextId());
    }

    public function testTimestampCanBeRecovered(): void
    {
        $snowflake = new Snowflake();
        $id = $snowflake->nextId();
        $timestamp = $snowflake->timestampOf($id);
        $this->assertLessThanOrEqual(2000, abs($timestamp - (int) floor(microtime(true) * 1000)));
    }

    public function testInvalidWorkerIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Snowflake(workerId: 99);
    }
}
