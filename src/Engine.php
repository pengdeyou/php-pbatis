<?php

declare(strict_types=1);

namespace Pbatis;

use Pbatis\Cache\ArrayCache;
use Pbatis\Cache\CacheInterface;
use Pbatis\Dialect\Dialect;
use Pbatis\Dialect\MssqlDialect;
use Pbatis\Dialect\MySqlDialect;
use Pbatis\Dialect\OracleDialect;
use Pbatis\Dialect\PostgreSqlDialect;
use Pbatis\Dialect\SqliteDialect;
use Pbatis\Event\Event;
use Pbatis\Event\EventDispatcher;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Sql\CompiledStatement;
use Pbatis\Sql\Compiler\SqlCompiler;
use Pbatis\Sql\Delete;
use Pbatis\Sql\Insert;
use Pbatis\Sql\ProcedureCall;
use Pbatis\Sql\Select;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\Update;

/**
 * 引擎：连接池 + 方言 + 编译器。
 *
 * <p>对应 PyBatis 的 {@code create_engine()}。</p>
 *
 * <pre>{@code
 * $engine = create_engine('sqlite:///:memory:');
 * $engine = create_engine('mysql://user:pass@localhost:3306/mydb?charset=utf8mb4');
 * }</pre>
 */
class Engine
{
    private ConnectionPool $connectionPool;
    private EventDispatcher $events;
    private bool $echo;
    private Dialect $dialect;
    private SqlCompiler $compiler;
    private string $url;
    private array $options;
    private ?CacheInterface $cache = null;

    /** @var ConnectionPool[] 从库连接池（读路由） */
    private array $replicaPools = [];

    /** 读路由轮询游标。 */
    private int $replicaCursor = 0;

    /** 最近一次写入的时间戳（保护窗口用）。 */
    private float $lastWriteAt = 0.0;

    /** 写后保护窗口（毫秒）：窗口内的读仍走主库。 */
    private int $masterReadWindowMillis = 0;

    public function __construct(string $url, array $options = [])
    {
        $this->url = $url;
        $this->options = $options;
        $this->echo = (bool) ($options['echo'] ?? false);
        $this->dialect = $this->resolve_dialect($url, $options['dialect'] ?? null);
        $this->compiler = new SqlCompiler($this->dialect);
        $this->events = new EventDispatcher();
        $this->connectionPool = new ConnectionPool(
            factory: fn (): \PDO => $this->create_pdo(),
            maxSize: max(1, (int) ($options['pool_size'] ?? 8)),
            minIdle: max(0, (int) ($options['min_idle'] ?? 0)),
            borrowTimeout: max(0.0, (float) ($options['borrow_timeout'] ?? 30.0)),
            idleTimeout: max(0.0, (float) ($options['idle_timeout'] ?? 0.0)),
            maxLifetime: max(0.0, (float) ($options['max_lifetime'] ?? 0.0)),
            validateOnBorrow: (bool) ($options['validate_on_borrow'] ?? false),
            // 内存 SQLite 多 PDO 等于多个互不可见的库，强制共享单连接
            sharedSingle: $this->isInMemorySqlite($url),
            events: $this->events,
        );
        $this->cache = $this->resolve_cache($options['cache'] ?? null);
        $this->masterReadWindowMillis = max(0, (int) ($options['master_read_window_ms'] ?? 0));
        $this->replicaPools = $this->build_replica_pools(
            $options['replica'] ?? null,
            $options['dialect'] ?? null
        );
    }

    /**
     * 解析二级缓存配置。
     *
     * <p>支持 {@code true}（默认内存缓存）、{@see CacheInterface} 实例，
     * 或 {@code ['max_entries' => 2000, 'ttl' => 60]} 形式的参数数组。</p>
     */
    private function resolve_cache(mixed $config): ?CacheInterface
    {
        if ($config === null || $config === false) {
            return null;
        }
        if ($config instanceof CacheInterface) {
            return $config;
        }
        if ($config === true) {
            return new ArrayCache();
        }
        if (is_array($config)) {
            return new ArrayCache(
                maxEntries: max(1, (int) ($config['max_entries'] ?? 1024)),
                defaultTtl: max(0, (int) ($config['ttl'] ?? 0)),
            );
        }
        throw PbatisException::argumentError('cache 选项必须是 true、数组或 CacheInterface 实例');
    }

    /**
     * 注册事件监听器。
     *
     * <p>事件名见 {@see Event}：{@code before_cursor_execute} / {@code after_cursor_execute} /
     * {@code handle_error} / {@code begin} / {@code commit} / {@code rollback} /
     * {@code engine_connect} / {@code connect} / {@code first_connect} / {@code checkout} /
     * {@code checkin} / {@code reset} / {@code invalidate} / {@code close}。</p>
     *
     * <pre>{@code
     * $engine->on(Event::BEFORE_CURSOR_EXECUTE, function (Connection $conn, CompiledStatement $st) {
     *     error_log($st->sql);
     * });
     * }</pre>
     */
    public function on(string $event, callable $listener): self
    {
        $this->events->assertKnown(Event::ALL, $event);
        $this->events->listen($event, $listener);
        return $this;
    }

    /** 注册安全监听器（异常被吞掉并记录，不中断分发）。 */
    public function onSafe(string $event, callable $listener): self
    {
        $this->events->assertKnown(Event::ALL, $event);
        $this->events->listenSafe($event, $listener);
        return $this;
    }

    /** 移除事件监听器（不传监听器则移除该事件全部）。 */
    public function off(string $event, ?callable $listener = null): self
    {
        $this->events->remove($event, $listener);
        return $this;
    }

    /** 事件分发器。 */
    public function getEvents(): EventDispatcher
    {
        return $this->events;
    }

    /**
     * 挂载二级缓存（跨会话共享的查询缓存）。
     *
     * <p>不挂载时 ORM 只用会话内的一级缓存。挂载后同表写入会自动整表失效。</p>
     *
     * <pre>{@code
     * $engine->setCache(new ArrayCache(maxEntries: 2000));
     * }</pre>
     */
    public function setCache(?CacheInterface $cache): self
    {
        $this->cache = $cache;
        return $this;
    }

    /** 二级缓存后端（未启用时返回 null）。 */
    public function getCache(): ?CacheInterface
    {
        return $this->cache;
    }

    /**
     * 写语句执行后清理对应表的二级缓存。
     *
     * <p>所有 SQL 都经由 {@see Connection::execute()}，因此 flush、Query 批量更新/删除、
     * BulkOperation 以及原生 insert/update/delete 助手都会被覆盖。</p>
     */
    public function invalidateCacheForWrite(SqlElement $statement): void
    {
        if ($this->cache === null) {
            return;
        }
        $table = match (true) {
            $statement instanceof Insert => $statement->table->getName(),
            $statement instanceof Update => $statement->table->getName(),
            $statement instanceof Delete => $statement->table->getName(),
            default => null,
        };
        if ($table !== null) {
            $this->cache->clear($table);
        }
    }

    /** 便捷构造。 */
    public static function create(string $url, array $options = []): self
    {
        return new self($url, $options);
    }

    public function getDialect(): Dialect
    {
        return $this->dialect;
    }

    public function getCompiler(): SqlCompiler
    {
        return $this->compiler;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    /** 是否打印 SQL。 */
    public function echo(bool $echo = true): self
    {
        $this->echo = $echo;
        return $this;
    }

    public function isEcho(): bool
    {
        return $this->echo;
    }

    /** 从连接池借出连接（主库）。 */
    public function connect(): Connection
    {
        $connection = new Connection($this, $this->connectionPool->borrow());
        if ($this->events->has(Event::ENGINE_CONNECT)) {
            $this->events->dispatch(Event::ENGINE_CONNECT, [$connection]);
        }
        return $connection;
    }

    /**
     * 从连接池借出只读连接（从库）。
     *
     * <p>以下情况返回 null，调用方应回落到主库：</p>
     * <ul>
     *   <li>未配置从库</li>
     *   <li>处于写后保护窗口内（刚写完立刻读，避免主从延迟读不到）</li>
     *   <li>从库不可用（连接失败 / 池耗尽）</li>
     * </ul>
     */
    public function connectReplica(): ?Connection
    {
        if ($this->replicaPools === []) {
            return null;
        }
        if ($this->masterReadRequired()) {
            return null;
        }
        $poolIndex = $this->replicaCursor % count($this->replicaPools);
        $pool = $this->replicaPools[$poolIndex];
        $this->replicaCursor++;
        try {
            $pdo = $pool->borrow();
        } catch (\Throwable) {
            // 从库不可用 → 降级到主库
            return null;
        }
        $connection = new Connection($this, $pdo, true, $poolIndex);
        if ($this->events->has(Event::ENGINE_CONNECT)) {
            $this->events->dispatch(Event::ENGINE_CONNECT, [$connection]);
        }
        return $connection;
    }

    /** 是否配置了从库。 */
    public function hasReplica(): bool
    {
        return $this->replicaPools !== [];
    }

    /**
     * 写后保护窗口内必须读主库。
     *
     * <p>主从复制存在延迟，刚写完立刻从从库读可能读不到；开启
     * {@code master_read_window_ms} 可在写入后的指定时间内强制走主库。</p>
     */
    public function masterReadRequired(): bool
    {
        if ($this->masterReadWindowMillis <= 0 || $this->lastWriteAt <= 0.0) {
            return false;
        }
        return (microtime(true) - $this->lastWriteAt) * 1000.0 < $this->masterReadWindowMillis;
    }

    /** 记录一次写入（用于保护窗口判定）。 */
    public function markWrite(): void
    {
        $this->lastWriteAt = microtime(true);
    }

    /** 归还连接到池（由 Connection::close() 调用）。 */
    public function releaseConnection(\PDO $pdo): void
    {
        $this->connectionPool->release($pdo);
    }

    /** 丢弃损坏连接（由 Connection 在致命错误时调用）。 */
    public function discardConnection(\PDO $pdo): void
    {
        $this->connectionPool->discard($pdo);
    }

    /** 归还从库连接到池。 */
    public function releaseReplicaConnection(\PDO $pdo, int $poolIndex): void
    {
        if (!isset($this->replicaPools[$poolIndex])) {
            return;
        }
        $this->replicaPools[$poolIndex]->release($pdo);
    }

    /** 丢弃损坏的从库连接。 */
    public function discardReplicaConnection(\PDO $pdo, int $poolIndex): void
    {
        if (!isset($this->replicaPools[$poolIndex])) {
            return;
        }
        $this->replicaPools[$poolIndex]->discard($pdo);
    }

    /** 连接池运行统计。 */
    public function poolStats(): array
    {
        return $this->connectionPool->stats();
    }

    /** 底层连接池。 */
    public function getPool(): ConnectionPool
    {
        return $this->connectionPool;
    }

    /**
     * 事务上下文：回调内自动提交，异常自动回滚。
     *
     * <pre>{@code
     * $engine->begin(function (Connection $conn) {
     *     $conn->execute(insert($users)->values(['name' => '张三']));
     * });
     * }</pre>
     */
    public function begin(callable $work): mixed
    {
        $connection = $this->connect();
        try {
            $connection->begin();
            $result = $work($connection);
            $connection->commit();
            return $result;
        } catch (\Throwable $e) {
            $connection->rollback();
            throw $e;
        } finally {
            $connection->close();
        }
    }

    /**
     * 执行一条语句（自动提交）。
     *
     * <p>读语句在配置了从库且不在写后保护窗口内时走从库，其余走主库。</p>
     */
    public function execute(SqlElement $statement): Result
    {
        if ($this->isReadStatement($statement)) {
            $replica = $this->connectReplica();
            if ($replica !== null) {
                try {
                    return $replica->execute($statement);
                } finally {
                    $replica->close();
                }
            }
        }
        $connection = $this->connect();
        try {
            return $connection->execute($statement);
        } finally {
            $connection->close();
        }
    }

    /**
     * 调用存储过程。
     *
     * <p>走主库连接（存储过程可能有副作用，绝不能落到从库）。</p>
     *
     * <pre>{@code
     * $engine->callProcedure('add_order', [1, '张三']);
     * }</pre>
     *
     * @param string $name 过程名
     * @param array<int, mixed|\Pbatis\Sql\ProcedureParam> $params IN 参数
     */
    public function callProcedure(string $name, array $params = []): Result
    {
        return $this->execute(new ProcedureCall($name, $params, ProcedureCall::PROCEDURE));
    }

    /**
     * 调用标量函数并返回值。
     *
     * <pre>{@code
     * $total = $engine->callFunction('calc_total', [1]);
     * }</pre>
     */
    public function callFunction(string $name, array $params = []): mixed
    {
        return $this->execute(new ProcedureCall($name, $params, ProcedureCall::FUNCTION))->scalar();
    }

    /**
     * 调用表函数并返回结果集。
     *
     * <pre>{@code
     * $rows = $engine->callTableFunction('list_items', [1])->all();
     * }</pre>
     */
    public function callTableFunction(string $name, array $params = []): Result
    {
        return $this->execute(new ProcedureCall($name, $params, ProcedureCall::TABLE_FUNCTION));
    }

    /** 是否为读语句（只有查询可以走从库）。 */
    public function isReadStatement(SqlElement $statement): bool
    {
        return $statement instanceof Select;
    }

    /** 关闭连接池，释放所有连接。 */
    public function dispose(): void
    {
        $this->connectionPool->close();
        foreach ($this->replicaPools as $pool) {
            $pool->close();
        }
        $this->replicaPools = [];
    }

    // ---------- 内部 ----------

    /** 是否为 SQLite 内存库（必须共享单连接）。 */
    private function isInMemorySqlite(string $url): bool
    {
        return str_starts_with(strtolower($url), 'sqlite:')
            && str_contains($url, ':memory:');
    }

    /** 建立 PDO 连接。 */
    private function create_pdo(?string $url = null): \PDO
    {
        $url = $url ?? $this->url;
        $parsed = $this->parse_url($url);
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if (isset($this->options['options']) && is_array($this->options['options'])) {
            $options = $options + $this->options['options'];
        }
        try {
            $pdo = new \PDO($parsed['dsn'], $parsed['username'], $parsed['password'], $options);
        } catch (\PDOException $e) {
            throw PbatisException::databaseError('连接数据库失败：' . $url, $e);
        }
        return $pdo;
    }

    /**
     * 构建从库连接池。
     *
     * <p>主从库必须同构（方言一致），否则读到的数据语义会错乱，这里直接拒绝启动。</p>
     *
     * @param mixed $config 从库 URL 或 URL 列表
     */
    private function build_replica_pools(mixed $config, ?string $dialect): array
    {
        if ($config === null || $config === false || $config === []) {
            return [];
        }
        $urls = is_array($config) ? array_values($config) : [$config];
        $pools = [];
        foreach ($urls as $replicaUrl) {
            if (!is_string($replicaUrl) || $replicaUrl === '') {
                throw PbatisException::argumentError('replica 选项必须是数据库 URL 字符串或 URL 数组');
            }
            $replicaDialect = $this->resolve_dialect($replicaUrl, $dialect);
            if (get_class($replicaDialect) !== get_class($this->dialect)) {
                throw PbatisException::argumentError(
                    '主从库方言必须一致，主库为 ' . get_class($this->dialect)
                    . '，从库为 ' . get_class($replicaDialect));
            }
            $pools[] = new ConnectionPool(
                factory: fn (): \PDO => $this->create_pdo($replicaUrl),
                maxSize: max(1, (int) ($this->options['pool_size'] ?? 8)),
                minIdle: max(0, (int) ($this->options['min_idle'] ?? 0)),
                borrowTimeout: max(0.0, (float) ($this->options['borrow_timeout'] ?? 30.0)),
                idleTimeout: max(0.0, (float) ($this->options['idle_timeout'] ?? 0.0)),
                maxLifetime: max(0.0, (float) ($this->options['max_lifetime'] ?? 0.0)),
                validateOnBorrow: (bool) ($this->options['validate_on_borrow'] ?? false),
                sharedSingle: $this->isInMemorySqlite($replicaUrl),
                events: $this->events,
            );
        }
        return $pools;
    }

    /** 解析 URL → DSN 与账号。 */
    private function parse_url(string $url): array
    {
        $scheme = $this->extract_scheme($url);
        $driver = str_contains($scheme, '+') ? explode('+', $scheme)[0] : $scheme;

        if ($driver === 'sqlite') {
            // sqlite:///:memory: 与 sqlite:///path/to.db 都不是标准 URL，单独解析
            $path = substr($url, strlen('sqlite://'));
            $path = $path === '' ? ':memory:' : $path;
            $dsn = ($path === ':memory:' || $path === '/:memory:')
                ? 'sqlite::memory:'
                : 'sqlite:' . $path;
            return ['dsn' => $dsn, 'username' => null, 'password' => null];
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            throw PbatisException::argumentError('无法解析数据库 URL：' . $url);
        }
        $host = $parts['host'] ?? '127.0.0.1';
        $port = $parts['port'] ?? null;
        $database = isset($parts['path']) ? ltrim($parts['path'], '/') : '';
        $username = isset($parts['user']) ? urldecode($parts['user']) : null;
        $password = isset($parts['pass']) ? urldecode($parts['pass']) : null;
        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        $dsn = match ($driver) {
            'mysql', 'mariadb' => $this->build_dsn('mysql', [
                'host' => $host,
                'port' => $port,
                'dbname' => $database,
                'charset' => $query['charset'] ?? 'utf8mb4',
            ]),
            'postgres', 'postgresql', 'pgsql' => $this->build_dsn('pgsql', [
                'host' => $host,
                'port' => $port,
                'dbname' => $database,
            ]),
            'oracle' => $this->build_dsn('oci', [
                'dbname' => $database === '' ? '//' . $host . '/XE' : $database,
            ]),
            'mssql', 'sqlsrv' => $this->build_dsn('sqlsrv', [
                'host' => $host,
                'port' => $port,
                'dbname' => $database,
            ]),
            default => throw PbatisException::noSuchDialect($driver),
        };
        return ['dsn' => $dsn, 'username' => $username, 'password' => $password];
    }

    /** 从 URL 中取出协议名。 */
    private function extract_scheme(string $url): string
    {
        if (!preg_match('#^([a-zA-Z0-9+]+)://#', $url, $matches)) {
            throw PbatisException::argumentError('无法解析数据库 URL：' . $url);
        }
        return strtolower($matches[1]);
    }

    /** @param array<string, mixed> $parts */
    private function build_dsn(string $prefix, array $parts): string
    {
        $segments = [];
        foreach ($parts as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $segments[] = $key . '=' . $value;
        }
        return $prefix . ':' . implode(';', $segments);
    }

    /** 由 URL 或显式配置确定方言。 */
    private function resolve_dialect(string $url, ?string $configured): Dialect
    {
        if ($configured !== null && $configured !== '') {
            return $this->dialect_by_name($configured);
        }
        $scheme = $this->extract_scheme($url);
        $driver = str_contains($scheme, '+') ? explode('+', $scheme)[0] : $scheme;
        return $this->dialect_by_name(match ($driver) {
            'sqlite' => 'sqlite',
            'mysql', 'mariadb' => 'mysql',
            'postgres', 'postgresql', 'pgsql' => 'postgresql',
            'oracle' => 'oracle',
            'mssql', 'sqlsrv' => 'mssql',
            default => throw PbatisException::noSuchDialect($driver),
        });
    }

    private function dialect_by_name(string $name): Dialect
    {
        return match (strtolower($name)) {
            'sqlite' => new SqliteDialect(),
            'mysql', 'mariadb' => new MySqlDialect(),
            'postgresql', 'postgres', 'pgsql' => new PostgreSqlDialect(),
            'oracle' => new OracleDialect(),
            'mssql', 'sqlsrv' => new MssqlDialect(),
            default => throw PbatisException::noSuchDialect($name),
        };
    }
}
