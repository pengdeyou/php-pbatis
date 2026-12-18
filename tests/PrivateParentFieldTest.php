<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use PHPUnit\Framework\TestCase;

/**
 * 父类 private 属性必须被收集（与 Java 的 ReflectionKit.getFieldList 语义一致）。
 *
 * PHP 的 ReflectionClass::getProperties() **不返回父类 private 属性**，
 * 若直接遍历就会静默丢字段（数据写不进去）。
 */
#[Entity]
#[Table('ppf_base')]
class PpfBase extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    /** 父类 private 属性 */
    #[Column('base_note', length: 100)]
    private ?string $baseNote = null;

    public function baseNote(): ?string
    {
        return $this->baseNote;
    }

    public function setBaseNote(?string $note): void
    {
        $this->baseNote = $note;
    }
}

/** 子类：父类 private 属性 + 自身字段 */
#[Entity]
#[Table('ppf_child')]
class PpfChild extends PpfBase
{
    #[Column('child_tag', length: 50)]
    public ?string $childTag = null;
}

class PrivateParentFieldTest extends TestCase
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

    public function testParentPrivatePropertyIsRegistered(): void
    {
        $registry = $this->factory->getRegistry();
        $meta = $registry->metadataFor(PpfChild::class);

        $properties = array_map(static fn ($column) => $column->property, $meta->columns);
        $this->assertContains('baseNote', $properties, '父类 private 属性必须被收集');
        $this->assertContains('childTag', $properties);
        $this->assertContains('id', $properties);
    }

    public function testCreateAllIncludesParentPrivateColumn(): void
    {
        $schema = new \Pbatis\Schema\MetaData();
        $table = $schema->reflect($this->engine, 'ppf_child');
        $this->assertContains('base_note', $table->getColumnNames());
        $this->assertContains('child_tag', $table->getColumnNames());
    }

    public function testInsertAndQueryParentPrivateColumn(): void
    {
        $session = $this->factory->openSession();
        $child = new PpfChild();
        $child->childTag = 'tag-1';
        $child->setBaseNote('父类私有字段的值');
        $session->add($child);
        $session->flush();

        $loaded = $session->get(PpfChild::class, $child->id);
        $this->assertNotNull($loaded);
        $this->assertSame('父类私有字段的值', $loaded->baseNote(), '父类 private 字段必须能读回');
        $this->assertSame('tag-1', $loaded->childTag);
    }
}
