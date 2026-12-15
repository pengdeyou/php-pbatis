<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\CreatedAt;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\SoftDelete;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Attribute\TenantId;
use Pbatis\Orm\Attribute\UpdatedAt;
use Pbatis\Orm\Attribute\Version;
use Pbatis\Orm\Exception\OptimisticLockException;
use Pbatis\Orm\Interceptor\AbstractSessionInterceptor;
use Pbatis\Orm\Tenant\TenantContext;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Sql\Update;
use Pbatis\Types\IntegerType;
use Pbatis\Types\StringType;
use PHPUnit\Framework\TestCase;

/** 复合主键实体。 */
#[Entity]
#[Table('adv_lines')]
class AdvLine extends Model
{
    #[Id]
    #[Column('order_id', nullable: false)]
    public ?int $orderId = null;

    #[Id]
    #[Column('sku', length: 30, nullable: false)]
    public ?string $sku = null;

    #[Column('qty', nullable: false)]
    public ?int $qty = null;
}

/** 启用乐观锁的实体。 */
#[Entity]
#[Table('adv_docs')]
class AdvDoc extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[Version]
    #[Column('version')]
    public ?int $version = null;
}

/** 启用逻辑删除的实体。 */
#[Entity]
#[Table('adv_soft_items')]
class AdvSoftItem extends Model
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

/** 启用审计字段的实体。 */
#[Entity]
#[Table('adv_audits')]
class AdvAudit extends Model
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

/** 同时启用乐观锁与审计字段的实体。 */
#[Entity]
#[Table('adv_versions')]
class AdvVersion extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[Version(initial: 1)]
    #[Column('version')]
    public ?int $version = null;

    #[CreatedAt]
    #[Column('created_at')]
    public ?string $createdAt = null;

    #[UpdatedAt]
    #[Column('updated_at')]
    public ?string $updatedAt = null;
}

/** 启用租户隔离的实体。 */
#[Entity]
#[Table('adv_tenant_docs')]
class AdvTenantDoc extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 50)]
    public ?string $title = null;

    #[TenantId]
    #[Column('tenant_id')]
    public ?int $tenantId = null;
}

/** 测试用拦截器：记录事件并可改写实体。 */
class AdvInterceptor extends AbstractSessionInterceptor
{
    /** @var string[] */
    public array $events = [];

    public function before_insert(\Pbatis\Orm\Session $session, object $entity): void
    {
        $this->events[] = 'before_insert';
        if ($entity instanceof AdvDoc && $entity->title === null) {
            $entity->title = 'intercepted';
        }
    }

    public function after_insert(\Pbatis\Orm\Session $session, object $entity): void
    {
        $this->events[] = 'after_insert';
    }

    public function before_update(\Pbatis\Orm\Session $session, object $entity): void
    {
        $this->events[] = 'before_update';
    }

    public function after_query(\Pbatis\Orm\Session $session, string $entityClass, \Pbatis\Result $result): void
    {
        $this->events[] = 'after_query:' . $entityClass;
    }
}

/** ORM 高级能力测试：复合主键、乐观锁、逻辑删除、审计字段、拦截器。 */
class OrmAdvancedTest extends TestCase
{
    private Engine $engine;
    private SessionFactory $factory;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        // 注入独立注册表，避免与 OrmTest 共享进程级静态注册表
        $registry = new MetadataRegistry();
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($registry)
            ->build();
        $this->factory->createAll();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        $this->engine->dispose();
    }

    public function testCompositePrimaryKeyFindUpdateDelete(): void
    {
        $session = $this->factory->openSession();
        $line = new AdvLine();
        $line->orderId = 1;
        $line->sku = 'A-1';
        $line->qty = 5;
        $session->add($line);
        $session->commit();

        $found = $session->findByKey(AdvLine::class, ['orderId' => 1, 'sku' => 'A-1']);
        $this->assertNotNull($found);
        $this->assertSame(5, $found->qty);
        $this->assertSame($found, $session->findByKey(AdvLine::class, ['order_id' => 1, 'sku' => 'A-1']));

        $found->qty = 9;
        $session->commit();
        $session->close();

        $session2 = $this->factory->openSession();
        $again = $session2->findByKey(AdvLine::class, ['order_id' => 1, 'sku' => 'A-1']);
        $this->assertSame(9, $again->qty);

        $session2->delete($again);
        $session2->commit();
        $session2->close();

        $session3 = $this->factory->openSession();
        $this->assertNull($session3->findByKey(AdvLine::class, ['order_id' => 1, 'sku' => 'A-1']));
        $session3->close();
    }

    public function testOptimisticLockRejectsStaleUpdate(): void
    {
        $session = $this->factory->openSession();
        $doc = new AdvDoc();
        $doc->title = '初版';
        $session->add($doc);
        $session->commit();
        $this->assertSame(1, $doc->version);
        $session->close();

        $s1 = $this->factory->openSession();
        $s2 = $this->factory->openSession();
        $a = $s1->get(AdvDoc::class, $doc->id);
        $b = $s2->get(AdvDoc::class, $doc->id);
        $this->assertNotSame($a, $b);

        $a->title = '甲修改';
        $b->title = '乙修改';
        $s2->commit();                       // 先提交：version 1 → 2
        $this->assertSame(2, $b->version);

        try {
            $s1->commit();                   // 旧版本 1，应为 0 行受影响
            $this->fail('应当抛出乐观锁冲突');
        } catch (OptimisticLockException) {
            $this->assertTrue(true);
        }
        $s1->close();
        $s2->close();

        $verify = $this->factory->openSession();
        $this->assertSame('乙修改', $verify->get(AdvDoc::class, $doc->id)->title);
        $verify->close();
    }

    public function testSoftDeleteFiltersQueriesAndCanRestore(): void
    {
        $session = $this->factory->openSession();
        foreach (['甲', '乙'] as $name) {
            $item = new AdvSoftItem();
            $item->name = $name;
            $session->add($item);
        }
        $session->commit();
        $this->assertCount(2, $session->query(AdvSoftItem::class)->all());

        $items = $session->query(AdvSoftItem::class)->all();
        $session->delete($items[0]);
        $session->commit();

        $this->assertCount(1, $session->query(AdvSoftItem::class)->all());
        $this->assertSame(1, $session->query(AdvSoftItem::class)->count());
        $this->assertNull($session->get(AdvSoftItem::class, $items[0]->id));
        $this->assertTrue($items[0]->deleted);
        $session->close();

        $session2 = $this->factory->openSession();
        $deletedRow = $session2->execute(
            (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('adv_soft_items'))
        )->all();
        $this->assertCount(2, $deletedRow); // 物理行仍在
        $found = $session2->findByKey(AdvSoftItem::class, ['id' => $items[0]->id]);
        // find_by_key 走主键直接查，同样应用逻辑删除过滤
        $this->assertNull($found);
        $session2->close();

        $session3 = $this->factory->openSession();
        $alive = $session3->query(AdvSoftItem::class)->all();
        $this->assertCount(1, $alive);
        $session3->close();
    }

    public function testBulkQueryDeleteUsesSoftDelete(): void
    {
        $session = $this->factory->openSession();
        foreach (['甲', '乙'] as $name) {
            $item = new AdvSoftItem();
            $item->name = $name;
            $session->add($item);
        }
        $session->commit();

        $affected = $session->query(AdvSoftItem::class)
            ->where((new \Pbatis\Schema\Table('adv_soft_items'))->c->name->eq('甲'))  // 临时表未登记列定义，用不校验的 ->c-> 访问
            ->delete();
        $this->assertSame(1, $affected);
        $this->assertCount(1, $session->query(AdvSoftItem::class)->all());

        $countSelect = (new \Pbatis\Sql\Select())
            ->select(new \Pbatis\Sql\FunctionCall('COUNT', [new \Pbatis\Sql\ColumnRef(null, '*')]))
            ->selectFrom(new \Pbatis\Schema\Table('adv_soft_items'));
        $total = $session->execute($countSelect)->scalar();
        $this->assertEquals(2, $total);
        $session->close();
    }

    public function testAuditFieldsFilledOnInsertAndUpdate(): void
    {
        $session = $this->factory->openSession();
        $audit = new AdvAudit();
        $audit->title = '初版';
        $session->add($audit);
        $session->commit();
        $this->assertNotNull($audit->createdAt);
        $this->assertNotNull($audit->updatedAt);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $audit->createdAt);
        $session->close();

        // 用裸 SQL 把 updated_at 回拨，确保更新时确实刷新
        $auditTable = new \Pbatis\Schema\Table('adv_audits');
        $this->engine->execute((new Update($auditTable))
            ->set('updated_at', '2000-01-01 00:00:00')
            ->where($auditTable->id->eq($audit->id)));

        $session2 = $this->factory->openSession();
        $loaded = $session2->get(AdvAudit::class, $audit->id);
        $this->assertSame('2000-01-01 00:00:00', $loaded->updatedAt);
        $loaded->title = '改版';
        $session2->commit();
        $this->assertNotSame('2000-01-01 00:00:00', $loaded->updatedAt);
        $this->assertSame($audit->createdAt, $loaded->createdAt, '创建时间不应被更新覆盖');
        $session2->close();
    }

    public function testReadOnlyCommitDoesNotBumpVersionOrUpdatedAt(): void
    {
        $session = $this->factory->openSession();
        $doc = new AdvVersion();
        $doc->title = '版本测试';
        $session->add($doc);
        $session->commit();
        $version = $doc->version;
        $updatedAt = $doc->updatedAt;
        $session->close();

        // 只读加载 + 提交，不应产生 UPDATE（否则只读请求也会让版本 +1）
        $session2 = $this->factory->openSession();
        $loaded = $session2->get(AdvVersion::class, $doc->id);
        $this->assertSame($version, $loaded->version);
        $session2->commit();
        $this->assertSame($version, $loaded->version, '只读提交不能自增版本');
        $this->assertSame($updatedAt, $loaded->updatedAt, '只读提交不能刷新 updated_at');
        $session2->close();

        // 真有变更时还应正常自增
        // 回拨时间，确保真变更时确实刷新审计列（秒级时间戳同一秒内不可区分）
        $table = new \Pbatis\Schema\Table('adv_versions');
        $this->engine->execute((new Update($table))
            ->set('updated_at', '2000-01-01 00:00:00')
            ->where($table->id->eq($doc->id)));

        $session3 = $this->factory->openSession();
        $changed = $session3->get(AdvVersion::class, $doc->id);
        $changed->title = '改版';
        $session3->commit();
        $this->assertSame($version + 1, $changed->version);
        $this->assertNotSame('2000-01-01 00:00:00', $changed->updatedAt);
        $session3->close();
    }

    public function testInterceptorReceivesLifecycleEvents(): void
    {
        $interceptor = new AdvInterceptor();
        $freshEngine = new Engine('sqlite:///:memory:');
        $factory = SessionFactory::builder()
            ->engine($freshEngine)
            ->registry(new MetadataRegistry())
            ->interceptor($interceptor)
            ->build();
        $factory->createAll();

        $session = $factory->openSession();
        $doc = new AdvDoc();
        $session->add($doc);          // before_insert 应设置默认标题
        $session->commit();
        $this->assertSame('intercepted', $doc->title);
        $this->assertContains('before_insert', $interceptor->events);
        $this->assertContains('after_insert', $interceptor->events);

        $doc->title = '后续修改';
        $session->commit();
        $this->assertContains('before_update', $interceptor->events);

        $session->query(AdvDoc::class)->all();
        $this->assertContains('after_query:' . AdvDoc::class, $interceptor->events);
        $session->close();
        $freshEngine->dispose();
    }

    public function testTenantIsolationAutoFillAndContextScope(): void
    {
        $session = $this->factory->openSession();
        foreach ([1 => '租户甲', 2 => '租户乙'] as $tenant => $title) {
            TenantContext::call($tenant, function () use ($session, $title): void {
                $doc = new AdvTenantDoc();
                $doc->title = $title;
                $session->add($doc);
                $session->commit();
            });
        }
        $this->assertNull(TenantContext::get(), 'call() 结束后应恢复上下文');

        // 未设置上下文时拒绝访问租户实体
        try {
            $session->query(AdvTenantDoc::class)->all();
            $this->fail('租户实体在无上下文时应拒绝查询');
        } catch (\Pbatis\Orm\Exception\PbatisException) {
            $this->assertTrue(true);
        }

        TenantContext::set(1);
        $rows = $session->query(AdvTenantDoc::class)->all();
        $this->assertCount(1, $rows);
        $this->assertSame('租户甲', $rows[0]->title);
        $this->assertSame(1, $rows[0]->tenantId);
        $this->assertSame(1, $session->query(AdvTenantDoc::class)->count());

        $all = $session->execute((new \Pbatis\Sql\Select())
            ->select(new \Pbatis\Sql\FunctionCall('COUNT', [new \Pbatis\Sql\ColumnRef(null, '*')]))
            ->selectFrom(new \Pbatis\Schema\Table('adv_tenant_docs')))->scalar();
        $this->assertEquals(2, $all, '两个租户的行都应物理存在');

        TenantContext::set(2);
        $rows2 = $session->query(AdvTenantDoc::class)->all();
        $this->assertCount(1, $rows2);
        $this->assertSame('租户乙', $rows2[0]->title);
        $session->close();
    }
}
