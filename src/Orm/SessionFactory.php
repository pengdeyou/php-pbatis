<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Orm\Sharding\ShardedSession;

/**
 * 会话工厂。
 *
 * <pre>{@code
 * $factory = SessionFactory::builder()->engine($engine)->build();
 * $session = $factory->openSession();
 * }</pre>
 */
class SessionFactory
{
    /**
     * @param \Pbatis\Orm\Interceptor\SessionInterceptor[] $interceptors
     */
    /**
     * @param \Pbatis\Orm\Interceptor\SessionInterceptor[] $interceptors
     * @param array<string, Engine> $shards 分片 → 引擎（配置后开启水平分片）
     */
    public function __construct(
        private Engine $engine,
        private MetadataRegistry $registry,
        private array $interceptors = [],
        private array $shards = [],
        private ?string $shardColumn = null,
        private mixed $shardResolver = null,
    ) {
    }

    /** 构造器。 */
    public static function builder(): SessionFactoryBuilder
    {
        return new SessionFactoryBuilder();
    }

    /** 便捷构造。 */
    public static function of(Engine $engine, ?MetadataRegistry $registry = null): self
    {
        return new SessionFactory($engine, $registry ?? Model::registry());
    }

    public function getEngine(): Engine
    {
        return $this->engine;
    }

    public function getRegistry(): MetadataRegistry
    {
        return $this->registry;
    }

    /** 打开会话（配置了分片时返回分片会话）。 */
    /** @deprecated 用 {@see openSession()} 代替。 */
    public function open_session(mixed ...$args): Session
    {
        return $this->openSession(...$args);
    }

    public function openSession(): Session
    {
        if ($this->shards !== []) {
            if ($this->shardColumn === null) {
                throw PbatisException::argumentError('分片会话必须指定分片键列');
            }
            return new ShardedSession(
                $this->engine,
                $this->registry,
                $this->shards,
                $this->shardColumn,
                is_callable($this->shardResolver) ? $this->shardResolver : null,
                $this->interceptors
            );
        }
        return new Session($this->engine, $this->registry, $this->interceptors);
    }

    /** @return array<string, Engine> 分片 → 引擎 */
    public function getShards(): array
    {
        return $this->shards;
    }

    /** 按实体元数据建表（含 JOINED 子表、SINGLE_TABLE 列合并）。 */
    /** @deprecated 用 {@see createAll()} 代替。 */
    public function create_all(mixed ...$args): void
    {
        $this->createAll(...$args);
    }

    public function createAll(): void
    {
        $columnsByTable = [];
        foreach ($this->registry->discover() as $entity) {
            foreach ($entity->physicalTables() as $tableName => $table) {
                foreach ($table->getColumns() as $column) {
                    $columnsByTable[$tableName][$column->name] = $column;
                }
            }
        }
        $schema = new \Pbatis\Schema\MetaData();
        foreach ($columnsByTable as $tableName => $columns) {
            $table = new \Pbatis\Schema\Table($tableName);
            foreach ($columns as $column) {
                $table->appendColumn($column);
            }
            $schema->addTable($table);
        }
        $schema->createAll($this->engine);
        // 分片模式下每个分片都要建表
        foreach ($this->shards as $shardEngine) {
            $schema->createAll($shardEngine);
        }
    }
}
