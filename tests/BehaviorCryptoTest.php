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
use Pbatis\Schema\Table as SchemaTable;
use Pbatis\Types\BlindIndexType;
use Pbatis\Types\EncryptedType;
use PHPUnit\Framework\TestCase;

/** 加密字段实体。 */
#[Entity]
#[Table('behavior_secrets')]
class BehaviorSecret extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('token', type: EncryptedType::class)]
    public ?string $token = null;

    #[Column('token_hash', type: BlindIndexType::class)]
    public ?string $tokenHash = null;
}

/**
 * 跨语言行为一致性测试：B30 字段加密。
 *
 * <p>编号见 gbatis 仓库的 BEHAVIOR.md。</p>
 */
class BehaviorCryptoTest extends TestCase
{
    private Engine $engine;

    private SessionFactory $factory;

    protected function setUp(): void
    {
        EncryptedType::registerKey('default', 'behavior-secret');
        BlindIndexType::registerKey('default', 'behavior-index');

        $this->engine = new Engine('sqlite:///:memory:');
        $registry = new MetadataRegistry();
        $registry->register(BehaviorSecret::class);
        $this->factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($registry)
            ->build();
        $this->factory->createAll();
    }

    protected function tearDown(): void
    {
        EncryptedType::clearKeys();
        BlindIndexType::clearKeys();
        $this->engine->dispose();
    }

    public function testBehavior_B30_FieldEncryption(): void
    {
        $session = $this->factory->openSession();
        $secret = new BehaviorSecret();
        $secret->token = '机密';
        $secret->tokenHash = BlindIndexType::digest('default', '机密');
        $session->add($secret);
        $session->commit();

        // 库里存的是密文
        $rows = $session->execute(
            (new \Pbatis\Sql\Select())->selectFrom(new SchemaTable('behavior_secrets'))
        )->all();
        $this->assertNotSame('机密', $rows[0]['token'], 'B30 库中不应存明文');
        $this->assertNotSame('', (string) $rows[0]['token']);
        // 盲索引是确定性摘要
        $this->assertSame(
            BlindIndexType::digest('default', '机密'),
            $rows[0]['token_hash'],
            'B30 盲索引应为确定性摘要'
        );

        // 读回自动解密
        $loaded = $session->get(BehaviorSecret::class, $secret->id);
        $this->assertSame('机密', $loaded->token, 'B30 读取应自动解密');

        // 盲索引可精确命中
        $hit = $session->query(BehaviorSecret::class)
            ->filterBy(['tokenHash' => BlindIndexType::digest('default', '机密')])
            ->all();
        $this->assertCount(1, $hit, 'B30 盲索引查询应命中');
        $this->assertSame('机密', $hit[0]->token);
        $session->close();
    }

    public function testBehavior_B30_BlindIndexIsDeterministic(): void
    {
        $a = BlindIndexType::digest('default', '同一个值');
        $b = BlindIndexType::digest('default', '同一个值');
        $c = BlindIndexType::digest('default', '不同值');
        $this->assertSame($a, $b, 'B30 相同明文必须得到相同摘要');
        $this->assertNotSame($a, $c);
    }
}
