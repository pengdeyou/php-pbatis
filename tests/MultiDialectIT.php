<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Schema\Column as SchemaColumn;
use Pbatis\Schema\MetaData;
use Pbatis\Types\BooleanType;
use Pbatis\Types\IntegerType;
use Pbatis\Types\NumericType;
use Pbatis\Types\StringType;

use PHPUnit\Framework\Attributes\DataProvider;

use function Pbatis\insert;
use function Pbatis\select;
use PHPUnit\Framework\Attributes\Group;

/**
 * 多方言集成测试：MySQL / PostgreSQL / SQLite 真实数据库。
 *
 * <p>数据库不可用时自动跳过，保证没有这些服务的机器上构建依旧通过。</p>
 */
#[Group('integration')]
class MultiDialectIT extends \PHPUnit\Framework\TestCase
{
    /** @return array<string, array{url: string, user: ?string, password: ?string, dialect: string}> */
    public static function targets(): array
    {
        return [
            'mysql' => [
                'url' => getenv('HBATIS_IT_MYSQL_URL') ?: 'mysql://root:secret@127.0.0.1:53306/testdb',
                'user' => 'root',
                'password' => 'secret',
                'dialect' => 'mysql',
            ],
            'postgres' => [
                'url' => getenv('HBATIS_IT_POSTGRES_URL') ?: 'postgres://postgres:secret@127.0.0.1:55432/testdb',
                'user' => 'postgres',
                'password' => 'secret',
                'dialect' => 'postgresql',
            ],
            'sqlite' => [
                'url' => getenv('HBATIS_IT_SQLITE_URL') ?: 'sqlite:///:memory:',
                'user' => null,
                'password' => null,
                'dialect' => 'sqlite',
            ],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function targetProvider(): array
    {
        $data = [];
        foreach (self::targets() as $id => $config) {
            $data[$id] = [$id];
        }
        return $data;
    }

    private function connect(string $id): ?Engine
    {
        $config = self::targets()[$id];
        try {
            $engine = new Engine($config['url']);
            $connection = $engine->connect();
            $connection->pdo()->query('SELECT 1');
            $connection->close();
            return $engine;
        } catch (\Throwable $e) {
            $this->markTestSkipped('数据库不可用：' . $id . '（' . $e->getMessage() . '）');
            return null;
        }
    }

    #[DataProvider('targetProvider')]
    public function testCoreCrudRoundTrip(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        $metadata = new MetaData();
        $users = new \Pbatis\Schema\Table(
            'it_users',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50), ['nullable' => false]),
            SchemaColumn::make('balance', new NumericType(10, 2)),
            SchemaColumn::make('active', new BooleanType(), ['default' => true]),
        );
        $metadata->dropAll($engine);
        $metadata->createAll($engine);

        $result = $engine->execute(insert($users)->values([
            'name' => '张三',
            'balance' => '99.50',
            'active' => 1,
        ]));
        $this->assertNotNull($result->lastInsertId());

        $rows = $engine->execute(select($users)->where($users->name->eq('张三')))->all();
        $this->assertCount(1, $rows);
        $this->assertSame('张三', $rows[0]['name']);
        $this->assertSame(99.50, (float) $rows[0]['balance']);

        $engine->execute(
            (new \Pbatis\Sql\Update($users))->where($users->name->eq('张三'))->values(['name' => '李四'])
        );
        $rows = $engine->execute(select($users)->where($users->name->eq('李四')))->all();
        $this->assertCount(1, $rows);

        $deleted = $engine->execute((new \Pbatis\Sql\Delete($users))->where($users->name->eq('李四')))->rowCount();
        $this->assertSame(1, $deleted);
        $this->assertCount(0, $engine->execute(select($users))->all());
        $engine->dispose();
    }

    #[DataProvider('targetProvider')]
    public function testOrmRoundTrip(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        // 独立注册表：避免进程内其它测试实体干扰
        $registry = new \Pbatis\Orm\MetadataRegistry();
        $registry->register(ItUser::class);
        $factory = SessionFactory::builder()->engine($engine)->registry($registry)->build();

        $metadata = new MetaData();
        $metadata->addTable(new \Pbatis\Schema\Table(
            'it_orm_users',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
            SchemaColumn::make('balance', new NumericType(10, 2)),
        ));
        $metadata->dropAll($engine);
        $metadata->createAll($engine);

        $session = $factory->openSession();
        $user = new ItUser();
        $user->name = '王五';
        $user->balance = '10.20';
        $session->add($user);
        $session->commit();
        $this->assertNotNull($user->id);

        $session2 = $factory->openSession();
        $found = $session2->get(ItUser::class, $user->id);
        $this->assertNotNull($found);
        $this->assertSame('王五', $found->name);
        $this->assertSame(10.20, (float) $found->balance);
        $session2->close();
        $session->close();
        $engine->dispose();
    }

    #[DataProvider('targetProvider')]
    public function testBulkOperations(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        $registry = new \Pbatis\Orm\MetadataRegistry();
        $registry->register(ItBulkUser::class);
        $factory = SessionFactory::builder()->engine($engine)->registry($registry)->build();

        $metadata = new MetaData();
        $metadata->addTable(new \Pbatis\Schema\Table(
            'it_bulk_users',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
            SchemaColumn::make('balance', new NumericType(10, 2)),
            SchemaColumn::make('age', new IntegerType()),
        ));
        $metadata->dropAll($engine);
        $metadata->createAll($engine);

        $session = $factory->openSession();

        // 批量插入（多值 INSERT）
        $affected = $session->bulkInsert(ItBulkUser::class, [
            ['name' => '批量一', 'balance' => '10.20', 'age' => 20],
            ['name' => '批量二', 'balance' => '20.30', 'age' => 30],
            ['name' => '批量三', 'balance' => '30.40', 'age' => 40],
        ]);
        $this->assertSame(3, $affected);

        // 批量插入并回填主键
        $ids = $session->bulkInsertWithIds(ItBulkUser::class, [
            ['name' => '回填一', 'balance' => '1.00', 'age' => 1],
            ['name' => '回填二', 'balance' => '2.00', 'age' => 2],
        ]);
        $this->assertCount(2, $ids);
        $this->assertNotNull($ids[0]);
        $this->assertNotNull($ids[1]);
        $this->assertNotSame($ids[0], $ids[1]);

        // 批量更新（CASE WHEN；PostgreSQL 需显式类型转换，此处覆盖整型与数值列）
        $updated = $session->bulkUpdate(ItBulkUser::class, [
            ['id' => $ids[0], 'name' => '改名一', 'age' => 111],
            ['id' => $ids[1], 'name' => '改名二', 'age' => 222],
        ]);
        $this->assertSame(2, $updated);

        $rows = $session->query(ItBulkUser::class)
            ->filterBy(['name' => '改名一'])
            ->all();
        $this->assertCount(1, $rows);
        $this->assertSame(111, $rows[0]->age);
        $this->assertSame('改名一', $rows[0]->name);

        $rows2 = $session->query(ItBulkUser::class)->filterBy(['name' => '改名二'])->all();
        $this->assertSame(222, $rows2[0]->age);

        // 原始插入的三行仍在
        $this->assertCount(5, $session->query(ItBulkUser::class)->all());

        $session->close();
        $engine->dispose();
    }

    /**
     * CASE WHEN 批量更新在真库上的行为。
     *
     * <p>PostgreSQL 对未定型参数按 text 推断，写回整型列需要显式 CAST。</p>
     */
    #[DataProvider('targetProvider')]
    public function testSetCaseUpdate(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        $metadata = new MetaData();
        $users = new \Pbatis\Schema\Table(
            'it_case_users',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
            SchemaColumn::make('age', new IntegerType()),
        );
        $metadata->dropAll($engine);
        $metadata->createAll($engine);

        $engine->execute(insert($users)->values([
            ['name' => '甲', 'age' => 20],
            ['name' => '乙', 'age' => 40],
        ]));

        $update = (new \Pbatis\Sql\Update($users))
            ->setCase('name', [
                [$users->age->gt(30), '中年'],
            ], '青年')
            ->where($users->age->gt(0));

        $this->assertSame(2, $engine->execute($update)->rowCount());

        $rows = $engine->execute(select($users)->orderBy($users->id->asc()))->all();
        $this->assertSame('青年', $rows[0]['name']);
        $this->assertSame('中年', $rows[1]['name']);

        // CASE WHEN 写回整型列：PostgreSQL 需显式 CAST（未定型参数会被推断为 text）
        $update2 = (new \Pbatis\Sql\Update($users))
            ->setCase('age', [
                [$users->name->eq('中年'), 99],
            ], 1)
            ->where($users->name->eq('中年'));
        $this->assertSame(1, $engine->execute($update2)->rowCount());

        $rows2 = $engine->execute(select($users)->where($users->name->eq('中年')))->all();
        $this->assertSame(99, (int) $rows2[0]['age']);

        $engine->dispose();
    }

    /**
     * 实体级批量操作在真库上的行为。
     *
     * <p>重点覆盖主键回填：PostgreSQL / SQLite 走 RETURNING，MySQL 需按自增顺序推算。</p>
     */
    #[DataProvider('targetProvider')]
    public function testBulkEntityOperations(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        $registry = new \Pbatis\Orm\MetadataRegistry();
        $registry->register(ItBulkEntity::class);
        $factory = SessionFactory::builder()->engine($engine)->registry($registry)->build();

        $metadata = new MetaData();
        $metadata->addTable(new \Pbatis\Schema\Table(
            'it_bulk_entities',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
            SchemaColumn::make('balance', new NumericType(10, 2)),
            SchemaColumn::make('age', new IntegerType()),
        ));
        $metadata->dropAll($engine);
        $metadata->createAll($engine);

        $session = $factory->openSession();

        // 批量保存三个新实体（无主键 → 插入，主键须回填）
        $entities = [];
        for ($i = 1; $i <= 3; $i++) {
            $e = new ItBulkEntity();
            $e->name = '实体' . $i;
            $e->balance = $i . '.50';
            $e->age = $i * 10;
            $entities[] = $e;
        }
        $affected = $session->bulkSave($entities);
        $this->assertSame(3, $affected);

        $ids = [];
        foreach ($entities as $e) {
            $this->assertNotNull($e->id, '自增主键应回填');
            $ids[] = (int) $e->id;
        }
        $this->assertSame([1, 2, 3], $ids, '主键应按插入顺序连续回填');
        $this->assertCount(3, array_unique($ids));

        // 批量保存：一个已有主键（更新）+ 一个新实体（插入）
        $entities[0]->name = '改过的名字';
        $fresh = new ItBulkEntity();
        $fresh->name = '新的';
        $fresh->balance = '9.99';
        $fresh->age = 99;
        $affected2 = $session->bulkSave([$entities[0], $fresh]);
        $this->assertSame(2, $affected2);

        $rows = $session->query(ItBulkEntity::class)->orderBy('id')->all();
        $this->assertCount(4, $rows);
        $this->assertSame('改过的名字', $rows[0]->name);
        $this->assertSame(10, $rows[0]->age, '未改动的列应保持原值');
        $this->assertSame('新的', $rows[3]->name);

        // 批量删除
        $removed = $session->bulkRemove([$entities[1], $entities[2]]);
        $this->assertSame(2, $removed);
        $this->assertCount(2, $session->query(ItBulkEntity::class)->all());

        $session->close();
        $engine->dispose();
    }
    /**
     * 存储过程 / 函数调用在真库上的行为。
     *
     * <p>MySQL 走 {@code CALL}，PostgreSQL 走 {@code CALL} 与 {@code SELECT * FROM fn(?)}；
     * 参数在严格类型库上必须 CAST，否则函数签名匹配不到。</p>
     */
    #[DataProvider('targetProvider')]
    public function testProcedureCall(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        if ($id === 'sqlite') {
            $this->markTestSkipped('SQLite 不支持存储过程');
        }

        $metadata = new MetaData();
        $metadata->addTable(new \Pbatis\Schema\Table(
            'it_proc_items',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
        ));
        $metadata->dropAll($engine);
        $metadata->createAll($engine);

        $connection = $engine->connect();
        $pdo = $connection->pdo();
        if ($id === 'mysql') {
            $pdo->exec('DROP PROCEDURE IF EXISTS it_sp_add');
            $pdo->exec('DROP FUNCTION IF EXISTS it_fn_calc');
            $pdo->exec(
                'CREATE PROCEDURE it_sp_add(IN p_a INT, IN p_b VARCHAR(50)) BEGIN '
                . 'INSERT INTO it_proc_items (name) VALUES (p_b); SELECT p_a + 1 AS result; END'
            );
            $pdo->exec(
                'CREATE FUNCTION it_fn_calc(p_a INT) RETURNS INT DETERMINISTIC READS SQL DATA RETURN p_a * 2'
            );
        } else {
            $pdo->exec('DROP PROCEDURE IF EXISTS it_sp_add');
            $pdo->exec('DROP FUNCTION IF EXISTS it_fn_calc(int)');
            $pdo->exec('DROP FUNCTION IF EXISTS it_tf_list(int)');
            $pdo->exec(
                'CREATE PROCEDURE it_sp_add(p_a INT, p_b TEXT) AS $$ BEGIN '
                . 'INSERT INTO it_proc_items (name) VALUES (p_b); END $$ LANGUAGE plpgsql'
            );
            $pdo->exec(
                'CREATE FUNCTION it_fn_calc(p_a INT) RETURNS INT AS $$ SELECT p_a * 2 $$ LANGUAGE SQL'
            );
            // 重载版本：未定型参数会报「函数不唯一」，必须 CAST 才能确定签名
            $pdo->exec('DROP FUNCTION IF EXISTS it_fn_calc(text)');
            $pdo->exec(
                'CREATE FUNCTION it_fn_calc(p_a TEXT) RETURNS INT AS $$ SELECT length(p_a) $$ LANGUAGE SQL'
            );
            $pdo->exec(
                'CREATE FUNCTION it_tf_list(p_limit INT) RETURNS TABLE(id INT, name TEXT) AS $$ '
                . 'SELECT id, name FROM it_proc_items ORDER BY id LIMIT p_limit $$ LANGUAGE SQL'
            );
        }
        $connection->close();

        // 标量函数（PostgreSQL 下存在 int / text 两个重载，靠 CAST 选定签名）
        $value = $engine->callFunction('it_fn_calc', [21]);
        $this->assertEquals(42, (int) $value);

        // 存储过程（写入一行）
        $result = $engine->callProcedure('it_sp_add', [1, '来自存储过程']);
        if ($id === 'mysql') {
            $this->assertGreaterThan(0, $result->rowCount());
        }
        $rows = $engine->execute(
            (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('it_proc_items'))
        )->all();
        $this->assertCount(1, $rows);
        $this->assertSame('来自存储过程', $rows[0]['name']);

        // 表函数（仅 PostgreSQL）
        if ($id === 'postgres') {
            $items = $engine->callTableFunction('it_tf_list', [10])->all();
            $this->assertCount(1, $items);
            $this->assertSame('来自存储过程', $items[0]['name']);

            // 清理重载函数
            $cleanup = $engine->connect();
            $cleanup->pdo()->exec('DROP FUNCTION IF EXISTS it_fn_calc(int)');
            $cleanup->pdo()->exec('DROP FUNCTION IF EXISTS it_fn_calc(text)');
            $cleanup->close();
        }

        $engine->dispose();
    }


    /**
     * 建表幂等：重复执行 create_all 不应报错（各库的存在性查询语句不同）。
     */
    #[DataProvider('targetProvider')]
    public function testCreateAllIsIdempotent(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        $metadata = new MetaData();
        $metadata->addTable(new \Pbatis\Schema\Table(
            'it_ddl_items',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
        ));
        $metadata->dropAll($engine);
        $metadata->createAll($engine);
        $metadata->createAll($engine);   // 幂等：第二次应跳过
        $this->assertTrue($metadata->tableExists($engine, 'it_ddl_items'));

        $metadata->dropAll($engine);
        $this->assertFalse($metadata->tableExists($engine, 'it_ddl_items'));
        $engine->dispose();
    }


    /**
     * 版本化迁移在真库上的行为（各方言的 ALTER 语法不同）。
     */
    #[DataProvider('targetProvider')]
    public function testMigration(string $id): void
    {
        $engine = $this->connect($id);
        if ($engine === null) {
            return;
        }
        if ($id === 'sqlite') {
            $this->markTestSkipped('SQLite 不支持 DROP COLUMN，回滚路径由单测覆盖');
        }

        $metadata = new MetaData();
        $metadata->addTable(new \Pbatis\Schema\Table(
            'it_mig_users',
            $metadata,
            SchemaColumn::make('id', new IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            SchemaColumn::make('name', new StringType(50)),
        ));
        $metadata->dropAll($engine);
        $metadata->createAll($engine);

        // 清掉可能残留的版本表，保证从零开始
        $engine->execute(new \Pbatis\Sql\Literal(
            'DROP TABLE IF EXISTS ' . $engine->getDialect()->quoteIdentifier('pbatis_schema_version')
        ));

        $runner = new \Pbatis\Schema\Migration\MigrationRunner($engine, [
            \Pbatis\Schema\Migration\Migration::make('001', '加昵选列', [
                new \Pbatis\Schema\Migration\AddColumn(
                    'it_mig_users',
                    SchemaColumn::make('nickname', new StringType(50))
                ),
            ], [
                new \Pbatis\Schema\Migration\DropColumn('it_mig_users', 'nickname'),
            ]),
        ]);

        $this->assertSame(1, $runner->apply());
        $this->assertSame(['001'], $runner->appliedVersions());

        $reflected = (new MetaData())->reflect($engine, 'it_mig_users');
        $this->assertContains('nickname', $reflected->getColumnNames());

        // 回滚：列应被删掉
        $this->assertSame(1, $runner->rollback());
        $reflected = (new MetaData())->reflect($engine, 'it_mig_users');
        $this->assertNotContains('nickname', $reflected->getColumnNames());

        // 清理版本表
        $engine->execute(new \Pbatis\Sql\Literal(
            'DROP TABLE IF EXISTS ' . $engine->getDialect()->quoteIdentifier('pbatis_schema_version')
        ));
        $metadata->dropAll($engine);
        $engine->dispose();
    }

}


/** 集成测试实体。 */
#[Entity]
#[Table('it_orm_users')]
class ItUser extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('balance', type: NumericType::class)]
    public ?string $balance = null;
}

/** 批量操作集成测试实体。 */
#[Entity]
#[Table('it_bulk_users')]
class ItBulkUser extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('balance', type: NumericType::class)]
    public ?string $balance = null;

    #[Column('age')]
    public ?int $age = null;
}

/** 实体级批量操作集成测试实体。 */
#[Entity]
#[Table('it_bulk_entities')]
class ItBulkEntity extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public string $name = '';

    #[Column('balance', type: NumericType::class)]
    public ?string $balance = null;

    #[Column('age')]
    public ?int $age = null;
}
