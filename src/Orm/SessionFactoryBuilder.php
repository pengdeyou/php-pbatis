<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Engine;

/**
 * 会话工厂构造器。
 *
 * <p>PHP 不支持嵌套类声明，构造器单独成类。</p>
 */
final class SessionFactoryBuilder
{
    private ?Engine $engine = null;
    private ?MetadataRegistry $registry = null;

    /** @var array<string, Engine> 分片 → 引擎 */
    private array $shards = [];

    private ?string $shardColumn = null;

    private mixed $shardResolver = null;

    /** @var \Pbatis\Orm\Interceptor\SessionInterceptor[] */
    private array $interceptors = [];

    public function engine(Engine $engine): self
    {
        $this->engine = $engine;
        return $this;
    }

    public function registry(MetadataRegistry $registry): self
    {
        $this->registry = $registry;
        return $this;
    }

    /** 注册拦截器（可多次调用）。 */
    public function interceptor(Interceptor\SessionInterceptor ...$interceptors): self
    {
        foreach ($interceptors as $interceptor) {
            $this->interceptors[] = $interceptor;
        }
        return $this;
    }

    /**
     * 配置水平分片：每个分片是一个独立数据库。
     *
     * @param array<string, Engine> $shards 分片 ID → 引擎
     */
    public function shards(array $shards): self
    {
        $this->shards = $shards;
        return $this;
    }

    /** 分片键列名（数据库列名）。 */
    public function shardColumn(string $column): self
    {
        $this->shardColumn = $column;
        return $this;
    }

    /** 分片解析器：fn(mixed $value, string[] $shardIds): string。 */
    public function shardResolver(callable $resolver): self
    {
        $this->shardResolver = $resolver;
        return $this;
    }

    public function build(): SessionFactory
    {
        if ($this->engine === null) {
            throw Exception\PbatisException::argumentError('必须提供 Engine');
        }
        return new SessionFactory(
            $this->engine,
            $this->registry ?? Model::registry(),
            $this->interceptors,
            $this->shards,
            $this->shardColumn,
            $this->shardResolver
        );
    }
}
