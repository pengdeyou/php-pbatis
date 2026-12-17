<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\CreatedAt;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\ManyToOne;
use Pbatis\Orm\Attribute\OneToMany;
use Pbatis\Orm\Attribute\SoftDelete;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Attribute\UpdatedAt;
use Pbatis\Orm\Attribute\Version;
use Pbatis\Orm\Exception\OptimisticLockException;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Schema\Table as SchemaTable;
use Pbatis\Sql\ClauseList;
use PHPUnit\Framework\TestCase;

/** 普通用户（表名由类型名推导）。 */
#[Entity]
class BehaviorUser extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[Column('email', length: 120)]
    public ?string $email = null;

    #[Column('age')]
    public ?int $age = null;

    #[Column('balance')]
    public ?float $balance = null;

    #[Column('active')]
    public ?bool $active = null;
}

/** 显式表名的实体。 */
#[Entity]
#[Table('behavior_explicit_items')]
class BehaviorExplicitItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** 逻辑删除实体。 */
#[Entity]
#[Table('behavior_soft_items')]
class BehaviorSoftItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    #[SoftDelete]
    #[Column('deleted')]
    public ?bool $deleted = false;
}

/** 乐观锁实体。 */
#[Entity]
#[Table('behavior_versions')]
class BehaviorVersioned extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[Version(initial: 1)]
    #[Column('version')]
    public ?int $version = null;
}

/** 审计字段实体。 */
#[Entity]
#[Table('behavior_audits')]
class BehaviorAudit extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[CreatedAt]
    #[Column('created_at')]
    public ?string $createdAt = null;

    #[UpdatedAt]
    #[Column('updated_at')]
    public ?string $updatedAt = null;
}

/** 作者（关联的父实体）。 */
#[Entity]
#[Table('behavior_authors')]
class BehaviorAuthor extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    /** @var BehaviorBook[] */
    #[OneToMany(target: BehaviorBook::class, mappedBy: 'author')]
    public array $books = [];
}

/** 图书（关联的子实体）。 */
#[Entity]
#[Table('behavior_books')]
class BehaviorBook extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[Column('author_id')]
    public ?int $authorId = null;

    #[ManyToOne(target: BehaviorAuthor::class, foreignKey: 'author_id')]
    public ?BehaviorAuthor $author = null;
}

/**
 * 跨语言行为一致性测试（ORM 基础语义）。
 *
 * <p>条目编号见 gbatis 仓库的 BEHAVIOR.md（B01~B35）。</p>
 */
class BehaviorOrmTest extends TestCase
{
    private Engine $engine;

    private SessionFactory $factory;

    private MetadataRegistry $registry;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->registry = new MetadataRegistry();
        foreach ([
            BehaviorUser::class,
            BehaviorExplicitItem::class,
            BehaviorSoftItem::class,
            BehaviorVersioned::class,
            BehaviorAudit::class,
            BehaviorAuthor::class,
            BehaviorBook::class,
        ] as $entity) {
            $this->registry->register($entity);
        }
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($this->registry)
            ->build();
        $this->factory->createAll();
    }

    protected function tearDown(): void
    {
        $this->engine->dispose();
    }

    /** 行为用户表（用于拼条件）。 */
    private function userTable(): SchemaTable
    {
        return new SchemaTable('behavior_user');
    }

    // ---------- B01 表名推导 ----------

    public function testBehavior_B01_TableNameDerivation(): void
    {
        // 显式表名优先
        $explicit = $this->registry->metadataFor(BehaviorExplicitItem::class);
        $this->assertSame('behavior_explicit_items', $explicit->tableName);

        // 未显式声明时按类型名推导为蛇形
        $derived = $this->registry->metadataFor(BehaviorUser::class);
        $this->assertSame('behavior_user', $derived->tableName);
        $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $derived->tableName);
    }

    // ---------- B02 列名推导 ----------

    public function testBehavior_B02_ColumnNameDerivation(): void
    {
        $meta = $this->registry->metadataFor(BehaviorUser::class);
        // 显式列名优先
        $this->assertSame('email', $meta->getColumn('email')->column);
        // 未显式声明时按属性名推导为蛇形
        $this->assertSame('id', $meta->getColumn('id')->column);
        $this->assertContains('balance', $meta->getColumnNames());
    }

    // ---------- B05 自增主键回填 ----------

    public function testBehavior_B05_AutoIncrementBackfill(): void
    {
        $session = $this->factory->openSession();
        $user = new BehaviorUser();
        $user->name = '张三';
        $session->add($user);
        $session->commit();

        $this->assertNotNull($user->id);
        $this->assertGreaterThan(0, $user->id);
        $session->close();
    }

    // ---------- B07 NULL 语义 ----------

    public function testBehavior_B07_NullSemantics(): void
    {
        $session = $this->factory->openSession();
        $user = new BehaviorUser();
        $user->name = '有邮箱';
        $user->email = 'a@example.com';
        $user->age = null;
        $session->add($user);
        $session->commit();

        $loaded = $session->get(BehaviorUser::class, $user->id);
        $this->assertNull($loaded->age, 'B07 null 值应原样往返');
        $this->assertSame('a@example.com', $loaded->email);
        $session->close();
    }

    // ---------- B09 自动时间戳 ----------

    public function testBehavior_B09_AutoTimestamp(): void
    {
        $session = $this->factory->openSession();
        $audit = new BehaviorAudit();
        $audit->title = '标题';
        $session->add($audit);
        $session->commit();

        $this->assertNotNull($audit->createdAt, 'B09 创建时间应自动填充');
        $this->assertNotNull($audit->updatedAt, 'B09 更新时间应自动填充');
        $session->close();
    }

    // ---------- B10 软删除标记 ----------

    public function testBehavior_B10_SoftDeleteMarker(): void
    {
        $session = $this->factory->openSession();
        $item = new BehaviorSoftItem();
        $item->name = '待删';
        $session->add($item);
        $session->commit();

        $this->assertFalse((bool) $item->deleted, 'B10 新增记录应为未删除状态');
        $session->close();
    }

    // ---------- B11 逻辑删除的删除行为 ----------

    public function testBehavior_B11_LogicDeleteBehavior(): void
    {
        $session = $this->factory->openSession();
        $item = new BehaviorSoftItem();
        $item->name = '甲';
        $session->add($item);
        $session->commit();

        $session->delete($item);
        $session->commit();

        // 查询自动过滤
        $this->assertCount(0, $session->query(BehaviorSoftItem::class)->all());
        $this->assertNull($session->get(BehaviorSoftItem::class, $item->id));
        // 物理行仍在（删除转成 UPDATE）
        $rows = $session->execute(
            (new \Pbatis\Sql\Select())->selectFrom(new SchemaTable('behavior_soft_items'))
        )->all();
        $this->assertCount(1, $rows, 'B11 逻辑删除不应物理删除');
        $this->assertTrue((bool) $rows[0]['deleted']);
        $session->close();
    }

    // ---------- B12 恢复 ----------

    public function testBehavior_B12_Restore(): void
    {
        $session = $this->factory->openSession();
        $item = new BehaviorSoftItem();
        $item->name = '乙';
        $session->add($item);
        $session->commit();

        $session->delete($item);
        $session->commit();
        $this->assertCount(0, $session->query(BehaviorSoftItem::class)->all());

        $session->restore($item);
        $session->commit();
        $this->assertCount(1, $session->query(BehaviorSoftItem::class)->all());
        $session->close();
    }

    // ---------- B13 乐观锁 ----------

    public function testBehavior_B13_OptimisticLock(): void
    {
        $session = $this->factory->openSession();
        $doc = new BehaviorVersioned();
        $doc->title = '初稿';
        $session->add($doc);
        $session->commit();
        $this->assertSame(1, $doc->version, 'B13 初始版本号应为 1');

        $doc->title = '修订';
        $session->commit();
        $this->assertSame(2, $doc->version, 'B13 更新后版本号应递增');

        // 另开一个会话加载同一行（快照版本 = 1）
        $session2 = $this->factory->openSession();
        $stale = $session2->get(BehaviorVersioned::class, $doc->id);
        $this->assertSame(2, $stale->version);

        // 外部把版本号改掉（模拟并发修改）
        $table = new SchemaTable('behavior_versions');
        $this->engine->execute((new \Pbatis\Sql\Update($table))
            ->set('version', 99)
            ->where($table->column('id')->eq($doc->id)));

        // 用过期快照提交 → 版本冲突
        $stale->title = '过期修改';
        $this->expectException(OptimisticLockException::class);
        $session2->commit();
    }

    // ---------- B15 事务语义 ----------

    public function testBehavior_B15_Transaction(): void
    {
        $session = $this->factory->openSession();
        $user = new BehaviorUser();
        $user->name = '回滚';
        $session->add($user);
        $session->rollback();

        $this->assertCount(0, $session->query(BehaviorUser::class)->all());
        $session->close();
    }

    // ---------- B16 批量插入返回行数 ----------

    public function testBehavior_B16_BatchInsertAffectedRows(): void
    {
        $session = $this->factory->openSession();
        $affected = $session->bulkInsert(BehaviorUser::class, [
            ['name' => 'a', 'age' => 1],
            ['name' => 'b', 'age' => 2],
            ['name' => 'c', 'age' => 3],
        ]);
        $this->assertSame(3, $affected);
        $this->assertCount(3, $session->query(BehaviorUser::class)->all());
        $session->close();
    }

    // ---------- B17 批量更新返回行数 ----------

    public function testBehavior_B17_BatchUpdateAffectedRows(): void
    {
        $session = $this->factory->openSession();
        $session->bulkInsert(BehaviorUser::class, [
            ['name' => 'a', 'age' => 1],
            ['name' => 'b', 'age' => 2],
        ]);
        $affected = $session->bulkUpdate(BehaviorUser::class, [
            ['id' => 1, 'name' => 'a2'],
            ['id' => 2, 'name' => 'b2'],
        ]);
        $this->assertSame(2, $affected);
        $session->close();
    }

    // ---------- B18 条件更新 / 删除 ----------

    public function testBehavior_B18_ConditionalUpdateDelete(): void
    {
        $session = $this->factory->openSession();
        foreach ([['a', 10], ['b', 20], ['c', 30]] as [$name, $age]) {
            $user = new BehaviorUser();
            $user->name = $name;
            $user->age = $age;
            $session->add($user);
        }
        $session->commit();

        $affected = $session->query(BehaviorUser::class)->filterBy(['name' => 'b'])->update(['age' => 99]);
        $this->assertSame(1, $affected, 'B18 条件更新只影响匹配行');

        $deleted = $session->query(BehaviorUser::class)->filterBy(['name' => 'a'])->delete();
        $this->assertSame(1, $deleted, 'B18 条件删除只影响匹配行');
        $this->assertCount(2, $session->query(BehaviorUser::class)->all());
        $session->close();
    }

    // ---------- B19 分页 ----------

    public function testBehavior_B19_Pagination(): void
    {
        $session = $this->factory->openSession();
        for ($i = 1; $i <= 5; $i++) {
            $user = new BehaviorUser();
            $user->name = 'u' . $i;
            $user->age = $i;
            $session->add($user);
        }
        $session->commit();

        $page = $session->query(BehaviorUser::class)->orderBy('id')->limit(2)->offset(1)->all();
        $this->assertCount(2, $page);
        $this->assertSame('u2', $page[0]->name);
        $this->assertSame('u3', $page[1]->name);
        $session->close();
    }

    // ---------- B22 表达式语义 ----------

    public function testBehavior_B22_ExpressionSemantics(): void
    {
        $session = $this->factory->openSession();
        foreach ([['甲', 10], ['乙', 20], ['丙', 30]] as [$name, $age]) {
            $user = new BehaviorUser();
            $user->name = $name;
            $user->age = $age;
            $session->add($user);
        }
        $session->commit();

        $table = $this->userTable();
        $this->assertCount(2, $session->query(BehaviorUser::class)->where($table->column('age')->gt(15))->all());
        $this->assertCount(1, $session->query(BehaviorUser::class)->where($table->column('name')->eq('甲'))->all());
        $this->assertCount(1, $session->query(BehaviorUser::class)->where($table->column('name')->like('甲'))->all());
        $this->assertCount(2, $session->query(BehaviorUser::class)->where($table->column('age')->in([10, 20]))->all());
        $session->close();
    }

    // ---------- B23 OR 条件优先级 ----------

    public function testBehavior_B23_OrGroupPrecedence(): void
    {
        $session = $this->factory->openSession();
        foreach ([['甲', 10], ['乙', 20], ['丙', 30]] as [$name, $age]) {
            $user = new BehaviorUser();
            $user->name = $name;
            $user->age = $age;
            $session->add($user);
        }
        $session->commit();

        $table = $this->userTable();
        // (age = 10 AND name = 甲) OR age = 30
        $condition = ClauseList::of($table->column('age')->eq(10))
            ->and($table->column('name')->eq('甲'))
            ->or($table->column('age')->eq(30));
        $rows = $session->query(BehaviorUser::class)->where($condition)->all();
        $this->assertCount(2, $rows, 'B23 OR 分组应按 SQL 优先级求值');
        $session->close();
    }

    // ---------- B25 类型转换 ----------

    public function testBehavior_B25_TypeConversion(): void
    {
        $session = $this->factory->openSession();
        $user = new BehaviorUser();
        $user->name = '类型';
        $user->age = 42;
        $user->balance = 12.34;
        $user->active = true;
        $session->add($user);
        $session->commit();

        $loaded = $session->get(BehaviorUser::class, $user->id);
        $this->assertSame(42, $loaded->age);
        $this->assertSame(12.34, $loaded->balance);
        $this->assertTrue((bool) $loaded->active);
        $session->close();
    }

    // ---------- B26 未命中 ----------

    public function testBehavior_B26_NotFound(): void
    {
        $session = $this->factory->openSession();
        $this->assertNull($session->get(BehaviorUser::class, 9999));
        $this->assertNull($session->query(BehaviorUser::class)->filterBy(['name' => '不存在'])->first());
        $this->assertSame(0, $session->query(BehaviorUser::class)->filterBy(['name' => '不存在'])->count());
        $session->close();
    }

    // ---------- B28 关联预加载 ----------

    public function testBehavior_B28_RelationPreload(): void
    {
        $session = $this->factory->openSession();
        $author = new BehaviorAuthor();
        $author->name = '莫言';
        $book = new BehaviorBook();
        $book->title = '蛙';
        $author->books = [$book];
        $session->add($author);
        $session->commit();

        $loaded = $session->get(BehaviorAuthor::class, $author->id);
        $this->assertCount(1, $loaded->books);
        $this->assertSame('蛙', $loaded->books[0]->title);
        $session->close();
    }

    // ---------- B29 关联赋值写外键 ----------

    public function testBehavior_B29_RelationWritesForeignKey(): void
    {
        $session = $this->factory->openSession();
        $author = new BehaviorAuthor();
        $author->name = '余华';
        $book = new BehaviorBook();
        $book->title = '活着';
        $book->author = $author;
        $session->add($author);
        $session->add($book);
        $session->commit();

        $this->assertSame($author->id, $book->authorId, 'B29 关联赋值应写入外键');
        $session->close();
    }
}
