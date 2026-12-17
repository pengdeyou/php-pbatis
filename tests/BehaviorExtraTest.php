<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Cache\ArrayCache;
use Pbatis\Engine;
use Pbatis\Ext\Snowflake;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use PHPUnit\Framework\TestCase;

/** 无主键实体。 */
#[Entity]
#[Table('behavior_no_key')]
class BehaviorNoKey extends Model
{
    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** 唯一索引实体。 */
#[Entity]
#[Table('behavior_unique_items')]
class BehaviorUniqueItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('code', length: 50, unique: true)]
    public ?string $code = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** 应用生成主键（雪花）的实体。 */
#[Entity]
#[Table('behavior_snow_items')]
class BehaviorSnowItem extends Model
{
    #[Id]
    #[Column('id')]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** 缓存实体 A：属性名与列名不同。 */
#[Entity]
#[Table('behavior_cache_items')]
class BehaviorCacheRow extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** 含未映射属性的实体（PHP 无 #[Column] 即不参与映射）。 */
#[Entity]
#[Table('behavior_ignored')]
class BehaviorIgnored extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;

    /** 没有 #[Column] 等映射注解 → 不参与列映射 */
    public ?string $note = null;
}

/** 表里存在未映射列的实体。 */
#[Entity]
#[Table('behavior_extra_cols')]
class BehaviorExtraCol extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** 缓存实体 B：同一张表，属性名不同（列名相同）。 */
#[Entity]
#[Table('behavior_cache_items')]
class BehaviorCacheAlias extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $label = null;
}

/**
 * 跨语言行为一致性测试（补充条目）。
 *
 * <p>编号见 gbatis 仓库的 BEHAVIOR.md。</p>
 */
class BehaviorExtraTest extends TestCase
{
    private Engine $engine;

    private SessionFactory $factory;

    private MetadataRegistry $registry;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:', ['cache' => true]);
        $this->registry = new MetadataRegistry();
        foreach ([
            BehaviorUniqueItem::class,
            BehaviorSnowItem::class,
            BehaviorCacheRow::class,
            BehaviorCacheAlias::class,
            BehaviorIgnored::class,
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

    // ---------- B04 主键 ----------

    public function testBehavior_B04_PrimaryKey(): void
    {
        // 无主键实体：登记时就应报「没有主键」错误，而不是静默通过
        $registry = new MetadataRegistry();
        $this->expectException(\Pbatis\Orm\Exception\PbatisException::class);
        $registry->register(BehaviorNoKey::class);
    }

    // ---------- B06 非自增主键 ----------

    public function testBehavior_B06_AssignedPrimaryKey(): void
    {
        $snowflake = new Snowflake();
        $session = $this->factory->openSession();
        $item = new BehaviorSnowItem();
        $item->id = $snowflake->nextId();
        $item->name = '雪花主键';
        $session->add($item);
        $session->commit();

        $this->assertNotNull($item->id);
        $loaded = $session->get(BehaviorSnowItem::class, $item->id);
        $this->assertNotNull($loaded);
        $this->assertSame('雪花主键', $loaded->name);
        $session->close();
    }

    // ---------- B14 唯一索引与零值 ----------

    public function testBehavior_B14_UniqueIndexZeroValue(): void
    {
        $session = $this->factory->openSession();
        foreach (['甲', '乙'] as $name) {
            $item = new BehaviorUniqueItem();
            $item->code = '';   // 零值
            $item->name = $name;
            $session->add($item);
        }
        // 唯一索引列的零值写 NULL，否则两条记录互相冲突
        $session->commit();
        $this->assertCount(2, $session->query(BehaviorUniqueItem::class)->all());

        $rows = $session->execute(
            (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('behavior_unique_items'))
        )->all();
        foreach ($rows as $row) {
            $this->assertNull($row['code'], 'B14 唯一索引列的零值应写 NULL');
        }
        $session->close();
    }

    // ---------- B20 缓存键 ----------

    public function testBehavior_B20_CacheKeyIncludesEntityType(): void
    {
        $session = $this->factory->openSession();
        $row = new BehaviorCacheRow();
        $row->name = '缓存值';
        $session->add($row);
        $session->commit();

        // 先用实体 A 填充二级缓存
        $this->assertSame('缓存值', $session->get(BehaviorCacheRow::class, $row->id)->name);

        // 同表不同实体类型：不能命中 A 的缓存（否则会拿到 A 的列结构）
        $alias = $session->get(BehaviorCacheAlias::class, $row->id);
        $this->assertNotNull($alias);
        $this->assertSame('缓存值', $alias->label, 'B20 缓存键必须包含实体类型');
        $session->close();
    }

    // ---------- B21 写入后缓存失效 ----------

    public function testBehavior_B21_CacheInvalidatedOnWrite(): void
    {
        $session = $this->factory->openSession();
        $row = new BehaviorCacheRow();
        $row->name = '旧值';
        $session->add($row);
        $session->commit();

        // 读一次，填充二级缓存
        $this->assertSame('旧值', $session->get(BehaviorCacheRow::class, $row->id)->name);

        // 更新后另一个会话必须读到新值（写操作使该表缓存整体失效）
        $row->name = '新值';
        $session->commit();

        $session2 = $this->factory->openSession();
        $this->assertSame('新值', $session2->get(BehaviorCacheRow::class, $row->id)->name);
        $session2->close();
        $session->close();
    }

    // ---------- B24 占位符风格 ----------

    public function testBehavior_B24_PlaceholderStyle(): void
    {
        $session = $this->factory->openSession();
        $user = new BehaviorUser();
        $user->name = '占位';
        $user->age = 30;
        $session->add($user);
        $session->commit();

        // 渲染出的 SQL 使用位置占位符 ?，参数按出现顺序绑定
        $table = new \Pbatis\Schema\Table('behavior_user');
        $select = (new \Pbatis\Sql\Select())
            ->selectFrom($table)
            ->where($table->column('age')->gt(10), $table->column('name')->eq('占位'));
        $compiled = $this->engine->getCompiler()->compile($select);
        $this->assertStringContainsString('?', $compiled->sql);
        $this->assertStringNotContainsString('$1', $compiled->sql);
        $this->assertCount(2, $compiled->getValues(), 'B24 参数个数应与占位符一致');
        $session->close();
    }

    // ---------- B27 列名大小写 / 未映射列忽略 ----------

    public function testBehavior_B27_UnmappedColumnIgnored(): void
    {
        // 表里多一列未被实体映射 → 读取时应忽略而不是报错
        $schema = new \Pbatis\Schema\MetaData();
        $schema->addTable(new \Pbatis\Schema\Table(
            'behavior_extra_cols',
            $schema,
            \Pbatis\Schema\Column::make('id', new \Pbatis\Types\IntegerType(), ['primary_key' => true, 'autoincrement' => true]),
            \Pbatis\Schema\Column::make('name', new \Pbatis\Types\StringType(50)),
            \Pbatis\Schema\Column::make('extra_col', new \Pbatis\Types\StringType(50)),
        ));
        $schema->createAll($this->engine);

        $this->registry->register(BehaviorExtraCol::class);
        $this->factory->createAll();

        $session = $this->factory->openSession();
        $row = new BehaviorExtraCol();
        $row->name = '正常';
        $session->add($row);
        $session->commit();

        $loaded = $session->get(BehaviorExtraCol::class, $row->id);
        $this->assertNotNull($loaded);
        $this->assertSame('正常', $loaded->name, 'B27 未映射的列应被忽略而不是报错');
        $session->close();
    }

    // ---------- B08 忽略字段 ----------

    public function testBehavior_B08_IgnoredField(): void
    {
        $session = $this->factory->openSession();
        $row = new BehaviorIgnored();
        $row->name = '有名字';
        $row->note = '不入库';
        $session->add($row);
        $session->commit();

        // 未映射属性不建列、不读写（新会话从库里读，验证确实没落库）
        $session2 = $this->factory->openSession();
        $loaded = $session2->get(BehaviorIgnored::class, $row->id);
        $this->assertSame('有名字', $loaded->name);
        $this->assertNull($loaded->note, 'B08 未映射属性不应参与读写');
        $session2->close();

        $rows = $session->execute(
            (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('behavior_ignored'))
        )->all();
        $this->assertArrayNotHasKey('note', $rows[0], 'B08 未映射属性不应建列');
        $session->close();
    }

}
