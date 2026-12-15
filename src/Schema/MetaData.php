<?php

declare(strict_types=1);

namespace Pbatis\Schema;

use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;

/**
 * 表与列的集合：建表、删表、反射。
 *
 * <p>对应 PyBatis 的 {@code MetaData}。</p>
 */
class MetaData
{
    /** @var array<string, Table> */
    private array $tables = [];

    /** 追加表。 */
    /** @deprecated 用 {@see addTable()} 代替。 */
    public function add_table(mixed ...$args): self
    {
        return $this->addTable(...$args);
    }

    public function addTable(Table $table): self
    {
        $this->tables[$table->getName()] = $table;
        return $this;
    }

    /** @return Table[] */
    public function tables(): array
    {
        return array_values($this->tables);
    }

    public function find(string $name): ?Table
    {
        return $this->tables[$name] ?? null;
    }

    /**
     * 按外键拓扑排序（父表在前）。
     *
     * @return Table[]
     */
    /** @deprecated 用 {@see sortedTables()} 代替。 */
    public function sorted_tables(mixed ...$args): array
    {
        return $this->sortedTables(...$args);
    }

    public function sortedTables(): array
    {
        $sorted = [];
        $visiting = [];
        $visited = [];

        $visit = function (Table $table) use (&$visit, &$sorted, &$visiting, &$visited): void {
            if (isset($visited[$table->getName()])) {
                return;
            }
            if (isset($visiting[$table->getName()])) {
                throw new PbatisException('外键存在循环引用：' . $table->getName());
            }
            $visiting[$table->getName()] = true;
            foreach ($table->getForeignKeys() as $foreignKey) {
                $parent = $this->tables[$foreignKey->targetTable] ?? null;
                if ($parent !== null && $parent !== $table) {
                    $visit($parent);
                }
            }
            unset($visiting[$table->getName()]);
            $visited[$table->getName()] = true;
            $sorted[] = $table;
        };

        foreach ($this->tables as $table) {
            $visit($table);
        }
        return $sorted;
    }

    /**
     * 建全部表（幂等）。
     *
     * <p>表已存在就跳过，索引已存在也跳过，因此可以反复执行而不会报错。
     * 注意：只负责「建表」，<strong>不会修改已有表的结构</strong>
     * （加列 / 改类型请用 ALTER）。</p>
     *
     * @param bool $force true 时无视存在性检查（表已存在会直接报错）
     */
    /** @deprecated 用 {@see createAll()} 代替。 */
    public function create_all(mixed ...$args): void
    {
        $this->createAll(...$args);
    }

    public function createAll(Engine $engine, bool $force = false): void
    {
        $builder = new DdlBuilder($engine->getDialect());
        foreach ($this->sortedTables() as $table) {
            if (!$force && $this->tableExists($engine, $table->getName())) {
                continue;
            }
            $engine->execute(new \Pbatis\Sql\Literal($builder->createTable($table)));
            foreach ($table->getIndexes() as $index) {
                if (!$force && $this->indexExists($engine, $index->name)) {
                    continue;
                }
                $engine->execute(new \Pbatis\Sql\Literal($builder->createIndex($table, $index)));
            }
        }
    }

    /** 表是否已存在。 */
    /** @deprecated 用 {@see tableExists()} 代替。 */
    public function table_exists(mixed ...$args): bool
    {
        return $this->tableExists(...$args);
    }

    public function tableExists(Engine $engine, string $tableName): bool
    {
        return $this->count_query($engine, $engine->getDialect()->tableExistsSql(), [$tableName]);
    }

    /** 索引是否已存在。 */
    /** @deprecated 用 {@see indexExists()} 代替。 */
    public function index_exists(mixed ...$args): bool
    {
        return $this->indexExists(...$args);
    }

    public function indexExists(Engine $engine, string $indexName): bool
    {
        return $this->count_query($engine, $engine->getDialect()->indexExistsSql(), [$indexName]);
    }

    /** 执行一条返回计数的查询，判断是否大于 0。 */
    private function count_query(Engine $engine, string $sql, array $params): bool
    {
        $connection = $engine->connect();
        try {
            $statement = $connection->pdo()->prepare($sql);
            $statement->execute($params);
            $row = $statement->fetch(\PDO::FETCH_NUM);
            return (int) ($row[0] ?? 0) > 0;
        } finally {
            $connection->close();
        }
    }

    /** 删全部表（外键反序）。 */
    /** @deprecated 用 {@see dropAll()} 代替。 */
    public function drop_all(mixed ...$args): void
    {
        $this->dropAll(...$args);
    }

    public function dropAll(Engine $engine): void
    {
        $builder = new DdlBuilder($engine->getDialect());
        foreach (array_reverse($this->sortedTables()) as $table) {
            $engine->execute(new \Pbatis\Sql\Literal($builder->dropTable($table)));
        }
    }

    /** 从数据库反射表结构。 */
    public function reflect(Engine $engine, string $tableName): Table
    {
        $connection = $engine->connect();
        try {
            $pdo = $connection->pdo();
            $columns = $engine->getDialect()->getName() === 'sqlite'
                ? $this->reflect_sqlite($pdo, $tableName)
                : $this->reflect_standard($pdo, $tableName);
            if ($columns === []) {
                throw PbatisException::noSuchTable($tableName);
            }
            return new Table($tableName, $this, ...$columns);
        } catch (\PDOException $e) {
            throw PbatisException::databaseError('反射表结构失败：' . $tableName, $e);
        } finally {
            $connection->close();
        }
    }

    /** 反射（SQLite：PRAGMA table_info）。 */
    private function reflect_sqlite(\PDO $pdo, string $tableName): array
    {
        $statement = $pdo->prepare('PRAGMA table_info(' . $tableName . ')');
        $statement->execute();
        $columns = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $columns[] = Column::make(
                (string) $row['name'],
                $this->resolve_type((string) ($row['type'] ?? 'VARCHAR')),
                ['nullable' => ((int) ($row['notnull'] ?? 0)) === 0]
            );
        }
        return $columns;
    }

    /** 反射（标准库：information_schema）。 */
    private function reflect_standard(\PDO $pdo, string $tableName): array
    {
        $sql = 'SELECT column_name, data_type, is_nullable FROM information_schema.columns '
            . 'WHERE table_name = ? ORDER BY ordinal_position';
        $statement = $pdo->prepare($sql);
        $statement->execute([$tableName]);
        $columns = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $columns[] = Column::make(
                // MySQL 8 的 information_schema 列名是大写，PostgreSQL 等是小写
                (string) ($row['column_name'] ?? $row['COLUMN_NAME'] ?? ''),
                $this->resolve_type((string) ($row['data_type'] ?? $row['DATA_TYPE'] ?? 'VARCHAR')),
                ['nullable' => strtoupper((string) ($row['is_nullable'] ?? $row['IS_NULLABLE'] ?? 'NO')) !== 'NO']
            );
        }
        return $columns;
    }

    private function resolve_type(string $dataType): \Pbatis\Types\Type
    {
        $type = strtolower($dataType);
        return match (true) {
            str_contains($type, 'int') => new \Pbatis\Types\IntegerType(),
            str_contains($type, 'bool') => new \Pbatis\Types\BooleanType(),
            str_contains($type, 'numeric'), str_contains($type, 'decimal') => new \Pbatis\Types\NumericType(),
            str_contains($type, 'float'), str_contains($type, 'double') => new \Pbatis\Types\FloatType(),
            str_contains($type, 'json') => new \Pbatis\Types\JsonType(),
            str_contains($type, 'blob'), str_contains($type, 'bytea') => new \Pbatis\Types\LargeBinaryType(),
            str_contains($type, 'text') => new \Pbatis\Types\TextType(),
            default => new \Pbatis\Types\StringType(255),
        };
    }
}
