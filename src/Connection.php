<?php

declare(strict_types=1);

namespace Pbatis;

use Pbatis\Event\Event;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Sql\BindParameter;
use Pbatis\Sql\CompiledStatement;
use Pbatis\Sql\Delete;
use Pbatis\Sql\Insert;
use Pbatis\Sql\SqlElement;
use Pbatis\Sql\Update;

/**
 * 数据库连接。
 *
 * <p>对应 PyBatis 的 {@code Connection}：{@code execute()} / {@code begin()} /
 * {@code commit()} / {@code rollback()}。</p>
 */
class Connection
{
    private bool $inTransaction = false;
    private bool $closed = false;

    public function __construct(
        private Engine $engine,
        private \PDO $pdo,
        private bool $replica = false,
        private ?int $poolIndex = null,
    ) {
    }

    /** 底层 PDO。 */
    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /** 是否为从库（只读）连接。 */
    public function isReplica(): bool
    {
        return $this->replica;
    }

    /**
     * 执行语句。
     *
     * @param SqlElement $statement 语句
     */
    public function execute(SqlElement $statement): Result
    {
        $isWrite = $statement instanceof Insert
            || $statement instanceof Update
            || $statement instanceof Delete;
        if ($isWrite && $this->replica) {
            throw PbatisException::invalidTransactionState('只读（从库）连接不能执行写操作');
        }
        $compiled = $this->engine->getCompiler()->compile($statement);
        $result = $this->executeCompiled($compiled);
        // 写语句后整表失效二级缓存（所有写路径都经过这里）
        $this->engine->invalidateCacheForWrite($statement);
        if ($isWrite) {
            $this->engine->markWrite();
        }
        return $result;
    }

    /** 执行已编译的语句。 */
    /** @deprecated 用 {@see executeCompiled()} 代替。 */
    public function execute_compiled(mixed ...$args): Result
    {
        return $this->executeCompiled(...$args);
    }

    public function executeCompiled(CompiledStatement $compiled): Result
    {
        $events = $this->engine->getEvents();
        // before_cursor_execute：监听器可返回改写后的 SQL 文本
        if ($events->has(Event::BEFORE_CURSOR_EXECUTE)) {
            $rewritten = $events->dispatchFirst(
                Event::BEFORE_CURSOR_EXECUTE,
                [$this, $compiled]
            );
            if (is_string($rewritten) && $rewritten !== $compiled->sql) {
                $compiled = new CompiledStatement($rewritten, $compiled->params);
            }
        }
        if ($this->engine->isEcho()) {
            echo $compiled->sql . ' -- params: ' . json_encode(
                array_map(static fn (BindParameter $p) => $p->value, $compiled->params),
                JSON_UNESCAPED_UNICODE
            ) . PHP_EOL;
        }
        try {
            // DDL 走 exec()：MySQL 的 prepared statement 不支持 ALTER/CREATE；
            // PDO_PGSQL 在 prepare 无结果集的语句时会内部调用 lastval()，
            // 本会话没取过序列值时该查询报错，会把当前事务打成 aborted。
            if ($this->is_ddl($compiled->sql)) {
                $affected = $this->pdo->exec($compiled->sql);
                $result = new Result([], [], (int) $affected);
            } else {
                $statement = $this->pdo->prepare($compiled->sql);
                $this->bind_all($statement, $compiled->params);
                $statement->execute();
                $result = $this->build_result($statement);
            }
        } catch (\PDOException $e) {
            if ($events->has(Event::HANDLE_ERROR)) {
                $events->dispatch(Event::HANDLE_ERROR, [$this, $compiled, $e]);
            }
            throw PbatisException::databaseError('执行 SQL 失败：' . $compiled->sql, $e);
        }
        if ($events->has(Event::AFTER_CURSOR_EXECUTE)) {
            $events->dispatch(Event::AFTER_CURSOR_EXECUTE, [$this, $compiled, $result]);
        }
        return $result;
    }

    /** 由 PDOStatement 构造结果。 */
    private function build_result(\PDOStatement $statement): Result
    {
        if ($statement->columnCount() > 0) {
            // FETCH_BOTH：一次取回「按名」+「按位置」两种索引
            // （同名列如 SELECT u.id, o.id 按名取值只会保留最后一个）
            // 位置键是 0..列数-1；其余键是列名（列名是数字串时 PHP 会转成 int，
            // 用「小于列数」区分位置键与数字列名）
            $columnCount = $statement->columnCount();
            $raw = $statement->fetchAll(\PDO::FETCH_BOTH);
            $rows = [];
            $numeric = [];
            foreach ($raw as $row) {
                $assoc = [];
                $positional = [];
                foreach ($row as $key => $value) {
                    if (is_int($key) && $key >= 0 && $key < $columnCount) {
                        $positional[$key] = $value;
                        continue;
                    }
                    $assoc[$key] = $value;
                }
                ksort($positional);
                $rows[] = $assoc;
                $numeric[] = array_values($positional);
            }
            $names = array_keys($rows[0] ?? []);
            if ($names === []) {
                $meta = $statement->getColumnMeta(0);
                $names = $meta === false ? [] : [$meta['name'] ?? ''];
            }
            return new Result($names, $rows, count($rows), $this->lastInsertId(), $numeric);
        }
        return new Result([], [], $statement->rowCount(), $this->lastInsertId());
    }

    /** 绑定参数（按类型绑定）。 */
    private function bind_all(\PDOStatement $statement, array $params): void
    {
        foreach ($params as $index => $param) {
            $position = $index + 1;
            if ($param->type !== null) {
                $param->type->bindValue($statement, $position, $param->value);
                continue;
            }
            $value = $param->value;
            if ($value === null) {
                $statement->bindValue($position, null, \PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $statement->bindValue($position, $value, \PDO::PARAM_BOOL);
            } elseif (is_int($value)) {
                $statement->bindValue($position, $value, \PDO::PARAM_INT);
            } elseif (is_float($value)) {
                $statement->bindValue($position, $value);
            } elseif (is_array($value)) {
                $statement->bindValue($position, json_encode($value, JSON_UNESCAPED_UNICODE));
            } elseif ($value instanceof \DateTimeInterface) {
                $statement->bindValue($position, $value->format('Y-m-d H:i:s'));
            } elseif ($value instanceof \BackedEnum) {
                $statement->bindValue($position, $value->value);
            } elseif ($value instanceof \Stringable) {
                $statement->bindValue($position, (string) $value);
            } else {
                $statement->bindValue($position, $value);
            }
        }
    }

    /** 是否为 DDL 语句（走 PDO::exec 而非 prepare）。 */
    private function is_ddl(string $sql): bool
    {
        // 去掉前导注释与空白
        $stripped = preg_replace('/^\s*(--[^\n]*\n|\/\*.*?\*\/\s*)*/s', '', $sql) ?? $sql;
        return preg_match(
            '/^(CREATE|ALTER|DROP|TRUNCATE|COMMENT|GRANT|REVOKE|RENAME)\b/i',
            ltrim($stripped)
        ) === 1;
    }

    /** 开启事务。 */
    public function begin(): void
    {
        if ($this->inTransaction) {
            return;
        }
        $this->pdo->beginTransaction();
        $this->inTransaction = true;
        $this->engine->getEvents()->dispatch(Event::BEGIN, [$this]);
    }

    public function commit(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
        $this->inTransaction = false;
        $this->engine->getEvents()->dispatch(Event::COMMIT, [$this]);
    }

    public function rollback(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
        $this->engine->getEvents()->dispatch(Event::ROLLBACK, [$this]);
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    /** 自增主键（部分驱动在会话内没有序列时会抛错，兜底返回 null）。 */
    /** @deprecated 用 {@see lastInsertId()} 代替。 */
    public function last_insert_id(mixed ...$args): mixed
    {
        return $this->lastInsertId(...$args);
    }

    public function lastInsertId(): mixed
    {
        try {
            return $this->pdo->lastInsertId();
        } catch (\PDOException) {
            return null;
        }
    }

    /** 是否已归还连接池。 */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** 丢弃连接（连接损坏时不归还连接池），随后归还槽位。 */
    public function discard(): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->replica) {
            $this->engine->discardReplicaConnection($this->pdo, $this->poolIndex ?? 0);
        } else {
            $this->engine->discardConnection($this->pdo);
        }
        $this->inTransaction = false;
        $this->closed = true;
    }

    /** 释放连接（归还连接池，幂等）。 */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
        $this->closed = true;
        if ($this->replica) {
            $this->engine->releaseReplicaConnection($this->pdo, $this->poolIndex ?? 0);
            return;
        }
        $this->engine->releaseConnection($this->pdo);
    }
}
