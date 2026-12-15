<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Schema\Column;
use Pbatis\Schema\MetaData;
use Pbatis\Schema\Table;
use Pbatis\Types\IntegerType;
use Pbatis\Types\NumericType;
use Pbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/** 测试夹具：统一的表结构与引擎。 */
abstract class Fixtures extends TestCase
{
    protected Engine $engine;
    protected MetaData $metadata;
    protected Table $users;
    protected Table $addresses;
    protected Table $orders;

    protected function setUpDatabase(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->metadata = new MetaData();

        $this->users = new Table(
            'users',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('name', new StringType(50), ['nullable' => false]),
            Column::make('email', new StringType(120)),
            Column::make('age', new IntegerType()),
            Column::make('balance', new NumericType(10, 2)),
            Column::make('active', new \Pbatis\Types\BooleanType(), ['default' => true]),
        );

        $this->addresses = new Table(
            'addresses',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('user_id', new IntegerType()),
            Column::make('city', new StringType(80)),
        );

        $this->orders = new Table(
            'orders',
            $this->metadata,
            Column::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            Column::make('user_id', new IntegerType()),
            Column::make('amount', new NumericType(10, 2)),
        );

        $this->metadata->createAll($this->engine);
    }

    protected function tearDownDatabase(): void
    {
        $this->engine->dispose();
    }

    /** 插入若干用户。 */
    protected function seedUsers(): void
    {
        $rows = [];
        foreach ([
            ['name' => '张三', 'email' => 'a@example.com', 'age' => 30, 'balance' => '100.50'],
            ['name' => '李四', 'email' => 'b@example.com', 'age' => 25, 'balance' => '200.00'],
            ['name' => '王五', 'email' => 'c@example.com', 'age' => 40, 'balance' => '300.25'],
            ['name' => '赵六', 'email' => null, 'age' => null, 'balance' => null],
        ] as $row) {
            $rows[] = $row + ['active' => 1];
        }
        $this->engine->begin(function ($connection) use ($rows): void {
            $connection->execute(
                (new \Pbatis\Sql\Insert($this->users))->values($rows)
            );
        });
    }
}
