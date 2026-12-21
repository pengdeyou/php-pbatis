<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Embedded;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\PropertyAccessor;
use Pbatis\Orm\SessionFactory;
use PHPUnit\Framework\TestCase;

/** 可嵌入的值对象（不继承 Model，不单独建表）。 */
class EmbeddedBase
{
    #[Column('tenant_id')]
    public ?int $tenantId = null;

    #[Column('title', length: 50)]
    public ?string $title = null;
}

/** 带列名前缀的嵌入值对象。 */
class EmbeddedAudit
{
    #[Column('created_by', length: 40)]
    public ?string $createdBy = null;
}

/** 嵌套嵌入：内层。 */
class EmbeddedInner
{
    #[Column('zip', length: 10)]
    public ?string $zip = null;
}

/** 嵌套嵌入：外层含一个内层。 */
class EmbeddedOuter
{
    #[Column('city', length: 40)]
    public ?string $city = null;

    #[Embedded]
    public EmbeddedInner $inner;
}

/** 宿主实体：两个嵌入字段 + 自有主键。 */
#[Entity]
#[Table('embedded_order')]
class EmbeddedOrder extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Embedded]
    public EmbeddedBase $base;

    #[Embedded(prefix: 'a_')]
    public EmbeddedAudit $audit;
}

/** 嵌套嵌入宿主。 */
#[Entity]
#[Table('embedded_nested')]
class EmbeddedNestedOrder extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Embedded]
    public EmbeddedOuter $addr;
}

/** 列名冲突：两个嵌入字段都映射 created_by。 */
#[Entity]
#[Table('embedded_conflict')]
class EmbeddedConflict extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Embedded]
    public EmbeddedAudit $a;

    #[Embedded]
    public EmbeddedAudit $b;
}

/**
 * B03 嵌入结构体摊平（PHP 侧以 #[Embedded] 实现，等价 Go 的非具名嵌入字段）。
 */
class BehaviorEmbeddedTest extends TestCase
{
    private Engine $engine;
    private MetadataRegistry $registry;
    private SessionFactory $factory;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->registry = new MetadataRegistry();
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($this->registry)
            ->build();
    }

    protected function tearDown(): void
    {
        $this->engine->dispose();
    }

    /** 行为 B03：嵌入字段摊平到宿主表，列名按内部属性 / prefix 生成。 */
    public function testBehavior_B03_EmbeddedFlattenAndColumnMapping(): void
    {
        $m = $this->registry->register(EmbeddedOrder::class);
        $names = $m->getColumnNames();
        sort($names);
        $this->assertSame(['a_created_by', 'id', 'tenant_id', 'title'], $names);

        // 物理表也含摊平后的列（用 PRAGMA 核对真实 DDL）
        $this->factory->createAll();
        $pdo = $this->engine->connect()->pdo();
        $dbCols = array_column($pdo->query("PRAGMA table_info('embedded_order')")->fetchAll(\PDO::FETCH_ASSOC), 'name');
        sort($dbCols);
        $this->assertSame(['a_created_by', 'id', 'tenant_id', 'title'], $dbCols);
    }

    /** 行为 B03：嵌入字段 CRUD 往返 —— 写对象点路径，读回对象点路径。 */
    public function testBehavior_B03_EmbeddedCrudRoundTrip(): void
    {
        $this->registry->register(EmbeddedOrder::class);
        $this->factory->createAll();
        $session = $this->factory->openSession();

        $order = new EmbeddedOrder();
        $order->base = new EmbeddedBase();
        $order->base->tenantId = 7;
        $order->base->title = 'Hello';
        $order->audit = new EmbeddedAudit();
        $order->audit->createdBy = 'alice';
        $session->add($order);
        $session->commit();
        $id = $order->id;
        $this->assertNotNull($id);
        $session->close();

        // 新 session 从库里重新读，确保真的落库到摊平列
        $session2 = $this->factory->openSession();
        $loaded = $session2->get(EmbeddedOrder::class, $id);
        $this->assertInstanceOf(EmbeddedOrder::class, $loaded);
        $this->assertSame(7, $loaded->base->tenantId);
        $this->assertSame('Hello', $loaded->base->title);
        $this->assertSame('alice', $loaded->audit->createdBy);
        $session2->close();
    }

    /** 行为 B03：点路径读写 —— 中间对象为 null 时自动实例化；读缺失返回 null。 */
    public function testBehavior_B03_PathReadWriteAutoInstantiate(): void
    {
        $order = new EmbeddedOrder();
        $this->assertNull(PropertyAccessor::getPath($order, 'base.tenantId'));

        PropertyAccessor::setPath($order, 'base.tenantId', 42);
        $this->assertInstanceOf(EmbeddedBase::class, $order->base);
        $this->assertSame(42, $order->base->tenantId);

        // 父类 private 属性仍兼容原有单段访问
        PropertyAccessor::setValue($order, 'id', 9);
        $this->assertSame(9, $order->id);
    }

    /** 行为 B03：嵌套嵌入递归摊平。 */
    public function testBehavior_B03_NestedEmbeddedFlatten(): void
    {
        $m = $this->registry->register(EmbeddedNestedOrder::class);
        $names = $m->getColumnNames();
        sort($names);
        $this->assertSame(['city', 'id', 'zip'], $names);

        $this->factory->createAll();
        $session = $this->factory->openSession();
        $order = new EmbeddedNestedOrder();
        $order->addr = new EmbeddedOuter();
        $order->addr->inner = new EmbeddedInner();
        PropertyAccessor::setPath($order, 'addr.city', 'Shenzhen');
        PropertyAccessor::setPath($order, 'addr.inner.zip', '518000');
        $session->add($order);
        $session->commit();
        $session->close();

        $session2 = $this->factory->openSession();
        $loaded = $session2->get(EmbeddedNestedOrder::class, $order->id);
        $this->assertSame('Shenzhen', $loaded->addr->city);
        $this->assertSame('518000', $loaded->addr->inner->zip);
        $session2->close();
    }

    /** 行为 B03：列名冲突报错（两个嵌入字段映射到同一列）。 */
    public function testBehavior_B03_ColumnConflictThrows(): void
    {
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('列名冲突');
        $this->registry->register(EmbeddedConflict::class);
    }

    /** 行为 B03：未声明 #[Embedded] 的普通实体零变化（回归保护）。 */
    public function testBehavior_B03_PlainEntityUnaffected(): void
    {
        $registry = new MetadataRegistry();
        $registry->register(BehaviorUser::class);
        $m = $registry->metadataFor(BehaviorUser::class);
        $this->assertContains('name', $m->getColumnNames());
        $this->assertContains('email', $m->getColumnNames());
        $this->assertNotContains('base.tenantId', $m->getColumnNames());
    }
}
