<?php

/**
 * pbatis 端到端示例：博客系统（作者 / 文章 / 标签）。
 *
 * 运行：php examples/blog.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\ManyToMany;
use Pbatis\Orm\Attribute\ManyToOne;
use Pbatis\Orm\Attribute\OneToMany;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Schema\Column as SchemaColumn;
use Pbatis\Schema\MetaData;
use Pbatis\Types\IntegerType;
use Pbatis\Types\StringType;

use function Pbatis\create_engine;
use function Pbatis\select;

#[Entity]
#[Table('authors')]
class Author extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 80)]
    public string $name = '';

    #[Column('email', length: 120)]
    public ?string $email = null;

    #[OneToMany(Post::class, mappedBy: 'author', cascade: true, orderBy: 'id')]
    public array $posts = [];
}

#[Entity]
#[Table('posts')]
class Post extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('title', length: 200)]
    public string $title = '';

    #[Column('body', type: \Pbatis\Types\TextType::class)]
    public ?string $body = null;

    #[Column('author_id')]
    public ?int $authorId = null;

    #[ManyToOne(Author::class, foreignKey: 'author_id')]
    public ?Author $author = null;

    #[ManyToMany(Tag::class, 'post_tag', 'post_id', 'tag_id')]
    public array $tags = [];
}

#[Entity]
#[Table('tags')]
class Tag extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 40)]
    public string $name = '';
}

// ---------- 1. 建库建表 ----------

$engine = create_engine('sqlite:///:memory:', ['echo' => false]);
$factory = SessionFactory::builder()->engine($engine)->build();

// ORM 实体建表
$factory->createAll();

// 多对多中间表用核心层建
$metadata = new MetaData();
$metadata->addTable(new Pbatis\Schema\Table(
    'post_tag',
    $metadata,
    SchemaColumn::make('post_id', new IntegerType(), ['primary_key' => true]),
    SchemaColumn::make('tag_id', new IntegerType(), ['primary_key' => true]),
));
$metadata->createAll($engine);

echo "建表完成\n";

// ---------- 2. 写入 ----------

$session = $factory->openSession();

$author = new Author();
$author->name = '莫言';
$author->email = 'mo@example.com';

$post1 = new Post();
$post1->title = '蛙';
$post1->body = '……';

$post2 = new Post();
$post2->title = '丰乳肥臀';
$post2->body = '……';

$php = new Tag();
$php->name = 'PHP';
$orm = new Tag();
$orm->name = 'ORM';

$post1->tags = [$php, $orm];
$author->posts = [$post1, $post2];

$session->add($author);
$session->commit();
$session->close();

echo "写入完成：作者 id={$author->id}，文章 id={$post1->id},{$post2->id}\n";

// ---------- 3. 查询 ----------

$session = $factory->openSession();

$found = $session->get(Author::class, $author->id);
echo "作者：{$found->name}，文章数：" . count($found->posts) . "\n";
foreach ($found->posts as $post) {
    echo "  - {$post->title}\n";
}

$post = $session->get(Post::class, $post1->id);
echo "文章《{$post->title}》作者：{$post->author->name}，标签："
    . implode('、', array_map(static fn (Tag $t): string => $t->name, $post->tags)) . "\n";

$hits = $session->query(Post::class)->filterBy(['title' => '蛙'])->one();
echo "按标题查询：{$hits->title}\n";

echo "文章总数：" . $session->query(Post::class)->count() . "\n";
$session->close();

// ---------- 4. 核心层 SQL ----------

$connection = $engine->connect();
$authors = new Pbatis\Schema\Table(
    'authors',
    null,
    SchemaColumn::make('id', new IntegerType()),
    SchemaColumn::make('name', new StringType(80)),
);
$result = $connection->execute(
    select($authors)->where($authors->name->contains('莫'))
);
foreach ($result->objects() as $row) {
    echo "核心层查询：{$row->id} {$row->name}\n";
}
$connection->close();

echo "全部完成\n";
