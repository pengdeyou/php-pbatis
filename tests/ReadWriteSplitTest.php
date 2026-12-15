<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Engine;
use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\MetadataRegistry;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use PHPUnit\Framework\TestCase;

/** 读写分离测试实体。 */
#[Entity]
#[Table('rw_items')]
class RwItem extends Model
{
    #[Id]
    #[Column('id', autoincrement: true)]
    public ?int $id = null;

    #[Column('name', length: 50)]
    public ?string $name = null;
}

/**
 * 读写分离（主从路由）测试。
 *
 * <p>用两个独立的 SQLite 文件库模拟主库与从库：主库能写、从库只有部分数据，
 * 借此区分查询实际落在了哪个库。</p>
 */
class ReadWriteSplitTest extends TestCase
{
    private string $masterPath = '';
    private string $replicaPath = '';
    private ?Engine $engine = null;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/pbatis_rw_' . getmypid() . '_' . uniqid();
        mkdir($dir, 0777, true);
        $this->masterPath = $dir . '/master.db';
        $this->replicaPath = $dir . '/replica.db';
    }

    protected function tearDown(): void
    {
        $this->engine?->dispose();
        foreach ([$this->masterPath, $this->replicaPath] as $path) {
            if ($path !== '' && file_exists($path)) {
                unlink($path);
            }
        }
        $dir = dirname($this->masterPath);
        if ($dir !== '' && is_dir($dir)) {
            @rmdir($dir);
        }
    }

    private function masterUrl(): string
    {
        return 'sqlite://' . $this->masterPath;
    }

    private function replicaUrl(): string
    {
        return 'sqlite://' . $this->replicaPath;
    }

    /**
     * 建立主从引擎并建表。
     *
     * @param array $options 额外引擎选项
     */
    private function engineWithReplica(array $options = []): Engine
    {
        $this->engine = new Engine($this->masterUrl(), $options + ['replica' => $this->replicaUrl()]);
        $factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($this->registry())
            ->build();
        $factory->createAll();
        return $this->engine;
    }

    /** 另一个引擎（用于往从库灌数据）。 */
    private function plainEngine(string $url): Engine
    {
        $engine = new Engine($url);
        $factory = SessionFactory::builder()
            ->engine($engine)
            ->registry($this->registry())
            ->build();
        $factory->createAll();
        return $engine;
    }

    /** 确保从库有表结构（从库不参与主引擎的 create_all）。 */
    private function ensureReplicaTables(): void
    {
        $engine = $this->plainEngine($this->replicaUrl());
        $engine->dispose();
    }

    /** 用主库连接直接查（绕开读写路由）。 */
    private function masterRows(Engine $engine): array
    {
        $connection = $engine->connect();
        try {
            return $connection->execute(
                (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('rw_items'))
            )->all();
        } finally {
            $connection->close();
        }
    }

    private function registry(): MetadataRegistry
    {
        $registry = new MetadataRegistry();
        $registry->register(RwItem::class);
        return $registry;
    }

    public function testWriteGoesToMasterAndReadGoesToReplica(): void
    {
        $engine = $this->engineWithReplica();
        $factory = SessionFactory::builder()
            ->engine($engine)
            ->registry($this->registry())
            ->build();

        // 主库写入
        $session = $factory->openSession();
        $item = new RwItem();
        $item->name = '只写主库';
        $session->add($item);
        $session->commit();
        $session->close();

        // 从库灌一条别的数据
        $replicaEngine = $this->plainEngine($this->replicaUrl());
        $replicaFactory = SessionFactory::builder()
            ->engine($replicaEngine)
            ->registry($this->registry())
            ->build();
        $replicaSession = $replicaFactory->openSession();
        $other = new RwItem();
        $other->name = '只写从库';
        $replicaSession->add($other);
        $replicaSession->commit();
        $replicaSession->close();

        // 读走从库：能读到「只写从库」，读不到「只写主库」
        $reader = $factory->openSession();
        $fromReplica = $reader->query(RwItem::class)->filterBy(['name' => '只写从库'])->all();
        $this->assertCount(1, $fromReplica, '查询应走从库');

        $fromMaster = $reader->query(RwItem::class)->filterBy(['name' => '只写主库'])->all();
        $this->assertCount(0, $fromMaster, '从库没有主库写入的数据');

        // 主库确实写进去了
        $masterRows = $this->masterRows($engine);
        $this->assertCount(1, $masterRows);
        $this->assertSame('只写主库', $masterRows[0]['name']);

        $replicaEngine->dispose();
    }

    public function testTransactionReadsFromMaster(): void
    {
        $engine = $this->engineWithReplica();
        $factory = SessionFactory::builder()
            ->engine($engine)
            ->registry($this->registry())
            ->build();

        $session = $factory->openSession();
        $item = new RwItem();
        $item->name = '事务内可见';
        $session->add($item);
        $session->commit();
        $session->close();

        // 从库是空的
        $replicaEngine = $this->plainEngine($this->replicaUrl());
        $this->assertCount(0, $replicaEngine->execute(
            (new \Pbatis\Sql\Select())->selectFrom(new \Pbatis\Schema\Table('rw_items'))
        )->all());

        // 事务内必须读主库（事务只存在于主库）
        $txSession = $factory->openSession();
        $txSession->begin();
        $found = $txSession->get(RwItem::class, $item->id);
        $this->assertNotNull($found, '事务内的读必须走主库');
        $this->assertSame('事务内可见', $found->name);
        $txSession->rollback();
        $txSession->close();

        $replicaEngine->dispose();
    }

    public function testMasterReadWindowForcesReadToMaster(): void
    {
        $engine = $this->engineWithReplica(['master_read_window_ms' => 60000]);
        $factory = SessionFactory::builder()
            ->engine($engine)
            ->registry($this->registry())
            ->build();

        $session = $factory->openSession();
        $item = new RwItem();
        $item->name = '刚写的';
        $session->add($item);
        $session->commit();
        $session->close();

        $this->assertTrue($engine->masterReadRequired(), '写入后应处于保护窗口');

        $reader = $factory->openSession();
        $found = $reader->get(RwItem::class, $item->id);
        $this->assertNotNull($found, '保护窗口内的读应走主库');
        $reader->close();
    }

    public function testReadFallsBackToMasterWhenReplicaUnavailable(): void
    {
        $badReplica = 'sqlite://' . sys_get_temp_dir() . '/pbatis_missing_' . getmypid() . '_' . uniqid() . '/nope.db';
        $this->engine = new Engine($this->masterUrl(), ['replica' => $badReplica]);
        $factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($this->registry())
            ->build();
        $factory->createAll();

        $session = $factory->openSession();
        $item = new RwItem();
        $item->name = '降级读';
        $session->add($item);
        $session->commit();

        $found = $session->get(RwItem::class, $item->id);
        $this->assertNotNull($found, '从库不可用时应降级到主库');
        $this->assertSame('降级读', $found->name);
        $session->close();
    }

    public function testDialectMismatchIsRejected(): void
    {
        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('主从库方言必须一致');
        new Engine('mysql://user:pass@127.0.0.1:3306/db', ['replica' => 'sqlite:///tmp/other.db']);
    }

    public function testReplicaConnectionRejectsWrite(): void
    {
        $engine = $this->engineWithReplica();
        $replica = $engine->connectReplica();
        $this->assertNotNull($replica);
        $this->assertTrue($replica->isReplica());

        $this->expectException(PbatisException::class);
        $this->expectExceptionMessage('只读');
        $replica->execute(
            (new \Pbatis\Sql\Insert(new \Pbatis\Schema\Table('rw_items')))->values(['name' => 'x'])
        );
    }

    public function testRefreshReadsFromMaster(): void
    {
        $engine = $this->engineWithReplica();
        $factory = SessionFactory::builder()
            ->engine($engine)
            ->registry($this->registry())
            ->build();

        $session = $factory->openSession();
        $item = new RwItem();
        $item->name = '初始';
        $session->add($item);
        $session->commit();
        $session->close();

        // 从库有同一行但是旧值（模拟主从延迟）
        $replicaEngine = $this->plainEngine($this->replicaUrl());   // 建表
        $replicaEngine->execute(
            (new \Pbatis\Sql\Insert(new \Pbatis\Schema\Table('rw_items')))
                ->values(['id' => $item->id, 'name' => '从库旧值'])
        );
        $replicaEngine->dispose();

        $reader = $factory->openSession();
        $entity = $reader->get(RwItem::class, $item->id);
        $this->assertNotNull($entity);
        $this->assertSame('从库旧值', $entity->name, '普通读走从库');

        // 主库改名 → refresh 必须读主库才能拿到新值
        $masterConnection = $engine->connect();
        $masterConnection->execute(
            (new \Pbatis\Sql\Update(new \Pbatis\Schema\Table('rw_items')))
                ->set('name', '主库改名')
                ->where((new \Pbatis\Schema\Table('rw_items'))->c->id->eq($item->id))  // 临时表未登记列定义，用不校验的 ->c-> 访问
        );
        $masterConnection->close();

        $reader->refresh($entity);
        $this->assertSame('主库改名', $entity->name, 'refresh 应读主库');
        $reader->close();
    }

    public function testEngineLevelExecuteRoutesByStatementType(): void
    {
        $this->ensureReplicaTables();
        $engine = $this->engineWithReplica();
        $table = new \Pbatis\Schema\Table('rw_items');

        // 写走主库
        $engine->execute((new \Pbatis\Sql\Insert($table))->values(['name' => '主库写入']));

        $masterRows = $this->masterRows($engine);
        $this->assertCount(1, $masterRows);
        $this->assertSame('主库写入', $masterRows[0]['name']);

        // 读走从库（从库为空）
        $replicaRows = $engine->execute((new \Pbatis\Sql\Select())->selectFrom($table))->all();
        $this->assertCount(0, $replicaRows);
    }

    public function testWithoutReplicaAllTrafficGoesToMaster(): void
    {
        $this->engine = new Engine($this->masterUrl());
        $factory = SessionFactory::builder()
            ->engine($this->engine)
            ->registry($this->registry())
            ->build();
        $factory->createAll();
        $this->assertFalse($this->engine->hasReplica());

        $session = $factory->openSession();
        $item = new RwItem();
        $item->name = '单库';
        $session->add($item);
        $session->commit();
        $session->close();

        $reader = $factory->openSession();
        $this->assertNotNull($reader->get(RwItem::class, $item->id));
        $reader->close();
    }
}
