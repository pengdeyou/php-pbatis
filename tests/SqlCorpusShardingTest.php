<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Model;
use Pbatis\Orm\SessionFactory;
use Pbatis\Sql\BinaryExpression;
use Pbatis\Sql\ColumnRef;
use Pbatis\Sql\OrderByElement;
use Pbatis\Sql\Select;
use PHPUnit\Framework\TestCase;

/**
 * 跨语言 SQL 语料对照 · 分片层（PHP 侧）。
 *
 * 语料的 sharding 段描述**分片意图**（写入路由 / 命中查询 / 广播 / 计数 /
 * 条件更新删 / 全局排序 / 全局分页），各语言用自己的分片 API 表达，
 * 断言**与路由算法无关**的不变量（取模 / 哈希都能过）。
 *
 * PHP 是**独立库级分片**（一个分片一个 Engine）—— 语义必须与 Go / Java /
 * Rust 的物理表级分片一致，差别只在「一句话发到哪个库、哪张表」。
 */
#[Entity]
#[Table('t_user')]
class CorpusShardUser extends Model
{
    #[Id]
    #[Column('id')]
    public ?int $id = null;

    #[Column('name')]
    public ?string $name = null;

    #[Column('user_id')]
    public ?int $userId = null;
}

class SqlCorpusShardingTest extends TestCase
{
    private string $dir = '';

    /** @var \Pbatis\Engine[] */
    private array $engines = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pbatis_corpus_shard_' . getmypid() . '_' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->engines as $engine) {
            $engine->dispose();
        }
        $this->engines = [];
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /** 读语料。 */
    private function corpus(): array
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/sql_corpus/corpus.json');
        $this->assertIsString($raw);
        $data = json_decode($raw, true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('sharding', $data);

        return $data['sharding'];
    }

    /** 建分片会话：一个分片一个独立 SQLite 库。 */
    private function session(array $sharding): \Pbatis\Orm\Session
    {
        $master = $this->engine('master.db');
        $shards = [];
        for ($i = 0; $i < (int) $sharding['shard_count']; $i++) {
            $shards['s' . $i] = $this->engine('shard' . $i . '.db');
        }

        $factory = SessionFactory::builder()
            ->engine($master)
            ->registry($this->registry())
            ->shards($shards)
            ->shardColumn($sharding['shard_key'])
            ->shardResolver(static fn (mixed $value, array $ids): string => $ids[(int) $value % count($ids)])
            ->build();
        $factory->createAll();

        return $factory->openSession();
    }

    private function engine(string $name): \Pbatis\Engine
    {
        $engine = new \Pbatis\Engine('sqlite://' . $this->dir . '/' . $name);
        $this->engines[] = $engine;

        return $engine;
    }

    private function registry(): \Pbatis\Orm\MetadataRegistry
    {
        $registry = new \Pbatis\Orm\MetadataRegistry();
        $registry->register(CorpusShardUser::class);

        return $registry;
    }

    public function testShardingMatchesPython(): void
    {
        $sharding = $this->corpus();
        $rows = $sharding['rows'];
        $total = count($rows);

        $session = $this->session($sharding);

        // 写入按分片键路由
        foreach ($rows as $row) {
            $model = new CorpusShardUser();
            $model->id = (int) $row['id'];
            $model->name = (string) $row['name'];
            $model->userId = (int) $row['user_id'];
            $session->add($model);
        }
        $session->commit();

        // 广播查询：全部
        $all = $session->query(CorpusShardUser::class)->all();
        $this->assertCount($total, $all, '广播查询应合并全部分片');

        // 命中查询：只返回该分片键的行
        $hit = $session->query(CorpusShardUser::class)
            ->where(BinaryExpression::of(new ColumnRef(null, 'user_id'), '=', 1))
            ->all();
        $wantHit = count(array_filter($rows, static fn (array $r): bool => (int) $r['user_id'] === 1));
        $this->assertCount($wantHit, $hit, '命中查询只应返回该分片键的行');

        // 计数 = 各分片之和
        $count = $session->query(CorpusShardUser::class)->count();
        $this->assertSame($total, (int) $count, '计数应是各分片之和');

        // 全局排序（合并后排序）
        $sorted = $session->query(CorpusShardUser::class)
            ->orderBy(new OrderByElement(new ColumnRef(null, 'id'), true))
            ->all();
        $this->assertCount($total, $sorted);
        $ids = array_map(static fn (object $u): int => (int) $u->id, $sorted);
        $sortedIds = $ids;
        sort($sortedIds);
        $this->assertSame($sortedIds, $ids, '合并后必须全局有序');

        // 全局分页：查询 → 排序 → 切片
        $page = $session->query(CorpusShardUser::class)
            ->orderBy(new OrderByElement(new ColumnRef(null, 'id'), true))
            ->limit(2)
            ->offset(2)
            ->all();
        $this->assertCount(2, $page, '第 2 页应有 2 条');
        $pageIds = array_map(static fn (object $u): int => (int) $u->id, $page);
        $this->assertSame([3, 4], $pageIds, '分页 = 查询 → 全局排序 → 切片');

        // 按分片键更新：只影响该键的行
        $session->execute(
            (new \Pbatis\Sql\Update(new \Pbatis\Schema\Table('t_user')))
                ->set('name', '改')
                ->where(BinaryExpression::of(new ColumnRef(null, 'user_id'), '=', 1))
        );
        $changed = $session->query(CorpusShardUser::class)
            ->where(BinaryExpression::of(new ColumnRef(null, 'name'), '=', '改'))
            ->all();
        $this->assertCount($wantHit, $changed, '按键更新只应影响该分片键的行');

        // 广播删除：全部
        // 广播删除：PHP 侧禁止无 WHERE 的全表删除（安全护栏），
        // 用「恒真条件」表达广播（不带分片键 → 仍走广播）
        $session->execute(
            (new \Pbatis\Sql\Delete(new \Pbatis\Schema\Table('t_user')))
                ->where(BinaryExpression::of(new ColumnRef(null, 'id'), '>', 0))
        );
        $left = $session->query(CorpusShardUser::class)->count();
        $this->assertSame(0, (int) $left, '广播删除后应为空');

        // 供对照脚本统计（与 Go / Rust 同款）
        fwrite(STDOUT, 'corpus cases: ' . count($sharding['cases']) . PHP_EOL);
    }
}
