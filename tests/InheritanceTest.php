<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\DiscriminatorColumn;
use Pbatis\Orm\Attribute\DiscriminatorValue;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Inheritance;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use PHPUnit\Framework\TestCase;

/** JOINED 继承根实体：员工。 */
#[Entity]
#[Table('inh_employees')]
#[Inheritance('JOINED')]
#[DiscriminatorColumn('dtype')]
class InhEmployee extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/** JOINED 子类：经理（含自有列 bonus）。 */
#[Entity]
#[Table('inh_managers')]
#[DiscriminatorValue('manager')]
class InhManager extends InhEmployee
{
    #[Column('bonus')]
    public ?int $bonus = null;
}

/** JOINED 子类：工程师（含自有列 language）。 */
#[Entity]
#[Table('inh_engineers')]
#[DiscriminatorValue('engineer')]
class InhEngineer extends InhEmployee
{
    #[Column('language', length: 30)]
    public ?string $language = null;
}

/** SINGLE_TABLE 继承根实体：支付。 */
#[Entity]
#[Table('inh_payments')]
#[Inheritance('SINGLE_TABLE')]
#[DiscriminatorColumn('ptype')]
class InhPayment extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('amount')]
    public ?int $amount = null;
}

/** SINGLE_TABLE 子类：信用卡支付。 */
#[Entity]
#[DiscriminatorValue('credit')]
class InhCreditPayment extends InhPayment
{
    #[Column('card_no', length: 20)]
    public ?string $cardNo = null;
}

/** 继承映射测试：JOINED 与 SINGLE_TABLE。 */
class InheritanceTest extends TestCase
{
    private Engine $engine;
    private SessionFactory $factory;

    protected function setUp(): void
    {
        $this->engine = new Engine('sqlite:///:memory:');
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry(new MetadataRegistry())
            ->build();
        $this->factory->createAll();
    }

    protected function tearDown(): void
    {
        $this->engine->dispose();
    }

    public function testMetadataParsesJoinedInheritance(): void
    {
        $registry = $this->factory->getRegistry();
        $root = $registry->metadataFor(InhEmployee::class);
        $manager = $registry->metadataFor(InhManager::class);

        $this->assertTrue($root->isJoined());
        $this->assertTrue($root->isInheritanceRoot());
        $this->assertSame('dtype', $root->discriminatorColumn->column);
        $this->assertNull($root->discriminatorValue);

        $this->assertTrue($manager->isJoined());
        $this->assertFalse($manager->isInheritanceRoot());
        $this->assertSame('manager', $manager->discriminatorValue);
        $this->assertSame('inh_employees', $manager->rootTableName);
        $this->assertSame('inh_managers', $manager->tableOfProperty('bonus'));
        $this->assertSame('inh_employees', $manager->tableOfProperty('name'));
    }

    public function testCreateAllBuildsJoinedTables(): void
    {
        $schema = new \Pbatis\Schema\MetaData();
        $root = $schema->reflect($this->engine, 'inh_employees');
        $manager = $schema->reflect($this->engine, 'inh_managers');
        $engineer = $schema->reflect($this->engine, 'inh_engineers');
        $this->assertContains('dtype', $root->getColumnNames());
        $this->assertContains('name', $root->getColumnNames());
        $this->assertContains('bonus', $manager->getColumnNames());
        $this->assertContains('id', $manager->getColumnNames());
        $this->assertContains('language', $engineer->getColumnNames());
    }

    public function testJoinedInsertAndQueryChild(): void
    {
        $session = $this->factory->openSession();
        $manager = new InhManager();
        $manager->name = '张经理';
        $manager->bonus = 5000;
        $session->add($manager);
        $session->commit();
        $this->assertNotNull($manager->id);
        $session->close();

        // 裸 SQL 校验两表都有行，鉴别器正确
        $rootRows = $this->engine->execute((new \Pbatis\Sql\Select())
            ->selectFrom(new \Pbatis\Schema\Table('inh_employees')))->all();
        $this->assertCount(1, $rootRows);
        $this->assertSame('manager', $rootRows[0]['dtype']);
        $childRows = $this->engine->execute((new \Pbatis\Sql\Select())
            ->selectFrom(new \Pbatis\Schema\Table('inh_managers')))->all();
        $this->assertCount(1, $childRows);
        $this->assertEquals(5000, $childRows[0]['bonus']);

        $session2 = $this->factory->openSession();
        $found = $session2->get(InhManager::class, $manager->id);
        $this->assertNotNull($found);
        $this->assertSame('张经理', $found->name);
        $this->assertEquals(5000, $found->bonus);
        $session2->close();
    }

    public function testJoinedUpdateChildAndInheritedColumns(): void
    {
        $session = $this->factory->openSession();
        $manager = new InhManager();
        $manager->name = '原姓名';
        $manager->bonus = 100;
        $session->add($manager);
        $session->commit();

        $manager->name = '新姓名';   // 根表列
        $manager->bonus = 200;       // 子表列
        $session->commit();
        $session->close();

        $session2 = $this->factory->openSession();
        $found = $session2->get(InhManager::class, $manager->id);
        $this->assertSame('新姓名', $found->name);
        $this->assertEquals(200, $found->bonus);
        $session2->close();
    }

    public function testJoinedDiscriminatorFiltersSiblingRows(): void
    {
        $session = $this->factory->openSession();
        $manager = new InhManager();
        $manager->name = '经理';
        $manager->bonus = 1;
        $engineer = new InhEngineer();
        $engineer->name = '工程师';
        $engineer->language = 'PHP';
        $session->add($manager);
        $session->add($engineer);
        $session->commit();

        $managers = $session->query(InhManager::class)->all();
        $engineers = $session->query(InhEngineer::class)->all();
        $this->assertCount(1, $managers);
        $this->assertCount(1, $engineers);
        $this->assertSame('经理', $managers[0]->name);
        $this->assertSame('工程师', $engineers[0]->name);
        $this->assertSame('PHP', $engineers[0]->language);

        // 查询工程师时不应混入经理（鉴别器隔离）
        $this->assertNull($session->get(InhEngineer::class, $manager->id));
        $session->close();
    }

    public function testJoinedDeleteRemovesBothTables(): void
    {
        $session = $this->factory->openSession();
        $manager = new InhManager();
        $manager->name = '待删除';
        $manager->bonus = 50;
        $session->add($manager);
        $session->commit();
        $id = $manager->id;
        $session->delete($manager);
        $session->commit();
        $session->close();

        $rootRows = $this->engine->execute((new \Pbatis\Sql\Select())
            ->selectFrom(new \Pbatis\Schema\Table('inh_employees')))->all();
        $childRows = $this->engine->execute((new \Pbatis\Sql\Select())
            ->selectFrom(new \Pbatis\Schema\Table('inh_managers')))->all();
        $this->assertCount(0, $rootRows);
        $this->assertCount(0, $childRows);
    }

    public function testJoinedRootQueryReturnsConcreteSubclasses(): void
    {
        $session = $this->factory->openSession();
        $manager = new InhManager();
        $manager->name = '经理';
        $manager->bonus = 300;
        $engineer = new InhEngineer();
        $engineer->name = '工程师';
        $engineer->language = 'Go';
        $session->add($manager);
        $session->add($engineer);
        $session->commit();

        // 查根类：应 hydrate 为具体子类
        $all = $session->query(InhEmployee::class)->orderBy('id asc')->all();
        $this->assertCount(2, $all);
        $this->assertInstanceOf(InhManager::class, $all[0]);
        $this->assertInstanceOf(InhEngineer::class, $all[1]);
        $this->assertEquals(300, $all[0]->bonus);
        $this->assertSame('Go', $all[1]->language);

        // get() 根类同样返回具体子类
        $one = $session->get(InhEmployee::class, $manager->id);
        $this->assertInstanceOf(InhManager::class, $one);
        $session->close();
    }

    public function testSingleTableRootQueryReturnsConcreteSubclasses(): void
    {
        $session = $this->factory->openSession();
        $credit = new InhCreditPayment();
        $credit->amount = 88;
        $credit->cardNo = '6222-9999';
        $session->add($credit);
        $session->commit();

        $all = $session->query(InhPayment::class)->all();
        $this->assertCount(1, $all);
        $this->assertInstanceOf(InhCreditPayment::class, $all[0]);
        $this->assertSame('6222-9999', $all[0]->cardNo);
        $session->close();
    }

    public function testSingleTableInheritance(): void
    {
        $registry = $this->factory->getRegistry();
        $root = $registry->metadataFor(InhPayment::class);
        $credit = $registry->metadataFor(InhCreditPayment::class);
        $this->assertTrue($root->isSingleTable());
        $this->assertSame('inh_payments', $credit->tableName);
        $this->assertSame('credit', $credit->discriminatorValue);

        $session = $this->factory->openSession();
        $payment = new InhCreditPayment();
        $payment->amount = 100;
        $payment->cardNo = '6222-0001';
        $session->add($payment);
        $session->commit();
        $session->close();

        $rows = $this->engine->execute((new \Pbatis\Sql\Select())
            ->selectFrom(new \Pbatis\Schema\Table('inh_payments')))->all();
        $this->assertCount(1, $rows);
        $this->assertSame('credit', $rows[0]['ptype']);
        $this->assertSame('6222-0001', $rows[0]['card_no']);

        $session2 = $this->factory->openSession();
        $found = $session2->get(InhCreditPayment::class, $payment->id);
        $this->assertNotNull($found);
        $this->assertEquals(100, $found->amount);
        $this->assertSame('6222-0001', $found->cardNo);
        $session2->close();
    }
}
