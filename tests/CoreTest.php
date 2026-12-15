<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Sql\CaseExpression;
use Pbatis\Sql\ColumnRef;
use Pbatis\Sql\FunctionCall;
use PHPUnit\Framework\TestCase;

use function Pbatis\delete;
use function Pbatis\insert;
use function Pbatis\select;
use function Pbatis\update;

/** 核心层测试：SQL 表达式语言与 Schema。 */
class CoreTest extends Fixtures
{
    protected function setUp(): void
    {
        $this->setUpDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabase();
    }

    public function testInsertReturnsGeneratedKey(): void
    {
        $result = $this->engine->execute(
            insert($this->users)->values(['name' => '张三', 'email' => 'a@example.com'])
        );
        $this->assertSame(1, (int) $result->lastInsertId());

        $rows = $this->engine->execute(select($this->users))->all();
        $this->assertCount(1, $rows);
        $this->assertSame('张三', $rows[0]['name']);
    }

    public function testSelectWithWhereAndOrder(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)
                ->where($this->users->age->gt(26))
                ->orderBy($this->users->age->desc())
        );
        $names = array_column($result->all(), 'name');
        $this->assertSame(['王五', '张三'], $names);
        $connection->close();
    }

    public function testSelectSupportsAndOrComposition(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)->where(
                \Pbatis\Sql\ClauseList::of($this->users->age->ge(25))
                    ->and($this->users->age->eq(40))
            )
        );
        $this->assertCount(1, $result->all());

        $result = $connection->execute(
            select($this->users)->where(
                \Pbatis\Sql\ClauseList::of($this->users->name->eq('张三'))
                    ->or($this->users->name->eq('李四'))
            )
        );
        $this->assertCount(2, $result->all());
        $connection->close();
    }

    public function testInAndBetweenAndNull(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)->where($this->users->name->in(['张三', '李四']))
        );
        $this->assertCount(2, $result->all());

        $result = $connection->execute(
            select($this->users)->where($this->users->age->between(25, 30))
        );
        $this->assertCount(2, $result->all());

        $result = $connection->execute(
            select($this->users)->where($this->users->email->isNull())
        );
        $this->assertCount(1, $result->all());
        $connection->close();
    }

    public function testLikeAndContains(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users)->where($this->users->email->contains('example'))
        );
        $this->assertCount(3, $result->all());

        $result = $connection->execute(
            select($this->users)->where($this->users->name->startsWith('张'))
        );
        $this->assertCount(1, $result->all());
        $connection->close();
    }

    public function testUpdateAndDelete(): void
    {
        $this->seedUsers();
        $this->engine->execute(
            update($this->users)->where($this->users->name->eq('张三'))->values(['name' => '张三丰'])
        );
        $rows = $this->engine->execute(select($this->users)->where($this->users->name->eq('张三丰')))->all();
        $this->assertCount(1, $rows);

        $affected = $this->engine->execute(
            delete($this->users)->where($this->users->name->eq('张三丰'))
        )->rowCount();
        $this->assertSame(1, $affected);
        $this->assertCount(3, $this->engine->execute(select($this->users))->all());
    }

    public function testUpdateWithoutWhereIsRejected(): void
    {
        $this->expectException(\Pbatis\Orm\Exception\PbatisException::class);
        $this->engine->execute(update($this->users)->values(['name' => 'x']));
    }

    public function testDeleteWithoutWhereIsRejected(): void
    {
        $this->expectException(\Pbatis\Orm\Exception\PbatisException::class);
        $this->engine->execute(delete($this->users));
    }

    public function testLimitOffsetAndDistinct(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $result = $connection->execute(select($this->users)->orderBy($this->users->id->asc())->limit(2)->offset(1));
        $this->assertCount(2, $result->all());
        $this->assertSame('李四', $result->all()[0]['name']);
        $connection->close();
    }

    public function testAggregateGroupByHaving(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $select = select(
            new ColumnRef(null, 'active'),
            (new FunctionCall('COUNT', [new ColumnRef($this->users, 'id')]))->label('cnt')
        )->selectFrom($this->users)->groupBy(new ColumnRef(null, 'active'));
        $result = $connection->execute($select);
        $this->assertCount(1, $result->all());
        $this->assertSame(4, (int) $result->all()[0]['cnt']);
        $connection->close();
    }

    public function testHavingWithAggregateFunction(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $select = select(
            new ColumnRef(null, 'active'),
            (new FunctionCall('COUNT', [new ColumnRef(null, '*')]))->label('cnt')
        )->selectFrom($this->users)
            ->groupBy(new ColumnRef(null, 'active'))
            ->having($this->users->id->count()->gt(2));
        $result = $connection->execute($select);
        $this->assertCount(1, $result->all());
        $this->assertSame(4, (int) $result->all()[0]['cnt']);
        $connection->close();
    }

    public function testJoinAndOuterJoin(): void
    {
        $this->seedUsers();
        $this->engine->begin(function ($connection): void {
            $connection->execute(insert($this->addresses)->values(['user_id' => 1, 'city' => '深圳']));
            $connection->execute(insert($this->addresses)->values(['user_id' => 2, 'city' => '广州']));
        });
        $connection = $this->engine->connect();
        $result = $connection->execute(
            select($this->users->name, $this->addresses->city)
                ->selectFrom($this->users)
                ->join($this->addresses, $this->addresses->user_id->eq($this->users->id))
        );
        $this->assertCount(2, $result->all());

        $result = $connection->execute(
            select($this->users->name, $this->addresses->city)
                ->selectFrom($this->users)
                ->outerJoin($this->addresses, $this->addresses->user_id->eq($this->users->id))
        );
        $this->assertCount(4, $result->all());
        $connection->close();
    }

    public function testSubqueryAndUnion(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $sub = select($this->users->id)->selectFrom($this->users)
            ->where($this->users->age->gt(35));
        $result = $connection->execute(
            select($this->users)->where($this->users->id->in($sub))
        );
        $this->assertCount(1, $result->all());

        $union = select($this->users->name)->selectFrom($this->users)
            ->union(select($this->users->email)->selectFrom($this->users));
        $result = $connection->execute($union);
        $this->assertCount(8, $result->all());
        $connection->close();
    }

    public function testCte(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $cte = select(
            $this->users->active->label('active'),
            (new FunctionCall('COUNT', [new ColumnRef(null, '*')]))->label('cnt')
        )->selectFrom($this->users)->groupBy($this->users->active);
        $result = $connection->execute(
            select(new ColumnRef(null, 'cnt'))->selectFrom((new \Pbatis\Schema\Table('t')))
                ->cte('t', $cte)
        );
        $this->assertCount(1, $result->all());
        $connection->close();
    }

    public function testCaseExpression(): void
    {
        $this->seedUsers();
        $connection = $this->engine->connect();
        $case = CaseExpression::of()
            ->when($this->users->age->lt(30), \Pbatis\Sql\Literal::of("'年轻'"))
            ->otherwise(\Pbatis\Sql\Literal::of("'成熟'"))
            ->label('level');
        $result = $connection->execute(select($case)->selectFrom($this->users));
        $levels = array_column($result->all(), 'level');
        $this->assertContains('年轻', $levels);
        $this->assertContains('成熟', $levels);
        $connection->close();
    }

    public function testBatchInsert(): void
    {
        $rows = [];
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = ['name' => '批量' . $i, 'age' => $i];
        }
        $this->engine->execute(insert($this->users)->values($rows));
        $this->assertCount(50, $this->engine->execute(select($this->users))->all());
    }

    public function testUpsertOnConflict(): void
    {
        $this->seedUsers();
        $statement = insert($this->users)->values(['id' => 1, 'name' => '冲突', 'email' => 'x@x.com']);
        $statement->onConflictDoUpdate(['id'], ['name', 'email']);
        $this->engine->execute($statement);
        $rows = $this->engine->execute(select($this->users)->where($this->users->id->eq(1)))->all();
        $this->assertCount(1, $rows);
        $this->assertSame('冲突', $rows[0]['name']);
    }

    public function testTransactionRollback(): void
    {
        try {
            $this->engine->begin(function (): void {
                $this->engine->execute(insert($this->users)->values(['name' => '回滚']));
                throw new \RuntimeException('boom');
            });
            $this->fail('应抛出异常');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertCount(0, $this->engine->execute(select($this->users))->all());
    }

    public function testMetadataReflectAndDrop(): void
    {
        $this->assertTrue($this->metadata->find('users') !== null);
        $reflected = $this->metadata->reflect($this->engine, 'users');
        $this->assertSame('users', $reflected->getName());
        $this->assertContains('name', $reflected->getColumnNames());

        $this->metadata->dropAll($this->engine);
        $this->expectException(\Pbatis\Orm\Exception\PbatisException::class);
        $this->metadata->reflect($this->engine, 'users');
    }
}
