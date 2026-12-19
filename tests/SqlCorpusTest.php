<?php

declare(strict_types=1);

namespace Pbatis\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pbatis\Dialect\Dialect;
use Pbatis\Dialect\MssqlDialect;
use Pbatis\Dialect\MySqlDialect;
use Pbatis\Dialect\OracleDialect;
use Pbatis\Dialect\PlaceholderStyle;
use Pbatis\Dialect\PostgreSqlDialect;
use Pbatis\Dialect\SqliteDialect;
use Pbatis\Engine;
use Pbatis\Schema\Column;
use Pbatis\Schema\MetaData;
use Pbatis\Schema\Table;
use Pbatis\Types\IntegerType;

use function Pbatis\select;

/**
 * 跨语言 SQL 语料对照（PHP 侧）。
 *
 * <p>语料本体是 {@code tests/fixtures/sql_corpus/corpus.json}，与 PyBatis 侧
 * （{@code pbatis/test/sql_corpus/corpus.json}）是同一份内容 —— 这里在 SQLite 上
 * 真实执行每条可执行语句，按语料声明断言行数 / 行内容 / 标量值，形成
 * 「同一条 SQL 在 PHP 与 Python 上结果一致」的强约束。</p>
 *
 * <p>方言专属语句（MySQL / PostgreSQL / Oracle / SQL Server）不在这里执行，
 * 与 Python 侧一致：由各自语言的编译层覆盖。</p>
 */
class SqlCorpusTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $corpus = [];

    /** @var list<array<string, mixed>> */
    private static array $statements = [];

    public static function setUpBeforeClass(): void
    {
        self::loadCorpus();
    }

    /** 读取语料（数据提供者在 setUpBeforeClass 之前调用，这里做懒加载）。 */
    private static function loadCorpus(): void
    {
        if (self::$corpus !== []) {
            return;
        }
        $raw = file_get_contents(__DIR__ . '/fixtures/sql_corpus/corpus.json');
        self::$corpus = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::$statements = self::$corpus['statements'];
    }

    /** 全部语料语句（编译层用）。 */
    public static function allCorpusProvider(): array
    {
        self::loadCorpus();
        $cases = [];
        foreach (self::$statements as $statement) {
            $cases[$statement['id']] = [$statement['id']];
        }
        return $cases;
    }

    /** 可在 SQLite 上执行的语句。 */
    public static function corpusProvider(): array
    {
        self::loadCorpus();
        $cases = [];
        foreach (self::$statements as $statement) {
            if (in_array($statement['dialect'], ['portable', 'sqlite'], true)) {
                $cases[$statement['id']] = [$statement['id']];
            }
        }
        return $cases;
    }

    #[DataProvider('corpusProvider')]
    public function testExecutesLikePython(string $id): void
    {
        $spec = $this->statementById($id);
        $skip = $this->skipReason($spec);
        if ($skip !== null) {
            $this->markTestSkipped($skip);
        }
        $engine = new Engine('sqlite:///:memory:');
        $pdo = $engine->connect()->pdo();

        foreach (self::$corpus['schema'] as $ddl) {
            $pdo->exec($ddl);
        }
        foreach ($this->seedIdsFor($spec) as $seedId) {
            $pdo->exec($this->seedById($seedId)['sql']);
        }

        $this->execute($engine, $pdo, $spec);
        $this->verify($engine, $pdo, $spec);
    }

    /**
     * 编译层：同一批语句用各方言渲染，验证参数占位符按方言原生风格转换、
     * 方言专属语法片段齐全。
     *
     * <p>与 Python 侧的编译层对齐（pbatis/test/sql_corpus/test_sql_corpus.py）。</p>
     */
    #[DataProvider('allCorpusProvider')]
    public function testCompilesForDialect(string $id): void
    {
        $spec = $this->statementById($id);
        $dialect = $this->dialectFor($spec['dialect']);

        [$sql, $values] = $this->toPositional((string) ($spec['sql'] ?? ''), $spec['params'] ?? []);
        if (!empty($spec['expr'])) {
            $sql = $this->buildExprSql($spec);
        }
        $rendered = $this->rewritePlaceholders($sql, $dialect->placeholderStyle());

        $this->assertNotSame('', trim($rendered), $id . '：渲染结果为空');
        // 方言原生风格不是 '?' 时，渲染后不应再有裸 '?'
        if ($dialect->placeholderStyle() !== PlaceholderStyle::Jdbc) {
            $this->assertStringNotContainsString('?', $rendered, $id . '：方言未替换占位符');
        }
        foreach ($spec['expect_contains'] ?? [] as $fragment) {
            // 语料里的 '%s' 表示「该方言的原生占位符」
            $want = $fragment === '%s' ? $dialect->renderPlaceholder(1) : $fragment;
            $this->assertStringContainsString($want, $rendered, $id . '：渲染结果缺少片段 ' . $want);
        }
    }

    // ---------- 执行 ----------

    private function execute(Engine $engine, PDO $pdo, array $spec): void
    {
        $mode = $spec['exec'] ?? 'execute';
        switch ($mode) {
            case 'script':
                $this->runScript($pdo, $spec['sql']);
                break;
            case 'driver':
                // 位置参数（? 占位符）
                $rows = $this->queryRows($pdo, $spec['sql'], $spec['params'] ?? []);
                if (($spec['expect_kind'] ?? null) === 'scalar') {
                    $this->assertScalar($spec, $rows === [] ? null : ($rows[0][0] ?? null));
                } else {
                    $this->assertRows($spec, $rows);
                }
                break;
            case 'executemany':
                foreach ($spec['params'] as $params) {
                    [$sql, $values] = $this->toPositional($spec['sql'], $params);
                    $statement = $pdo->prepare($sql);
                    $statement->execute($values);
                }
                break;
            case 'rows':
                $this->assertRows($spec, $this->querySpec($engine, $pdo, $spec));
                break;
            case 'scalar':
                $rows = $this->querySpec($engine, $pdo, $spec);
                $this->assertScalar($spec, $rows === [] ? null : ($rows[0][0] ?? null));
                break;
            default:
                $affected = $this->executeUpdate($engine, $pdo, $spec);
                if (array_key_exists('rowcount', $spec['expect'] ?? [])) {
                    $this->assertSame((int) $spec['expect']['rowcount'], $affected, $this->label($spec) . '：受影响行数不符');
                } else {
                    // DDL 等语句没有期望行数：断言「执行成功」（避免 PHPUnit 判为 risky）
                    $this->assertGreaterThanOrEqual(0, $affected, $this->label($spec) . '：执行应成功');
                }
                break;
        }
    }

    private function verify(Engine $engine, PDO $pdo, array $spec): void
    {
        $verify = $spec['verify'] ?? null;
        if (!$verify) {
            return;
        }
        foreach ($verify['setup'] ?? [] as $setup) {
            $pdo->exec($setup);
        }
        $mode = $verify['exec'] ?? 'rows';
        if ($mode === 'scalar') {
            $rows = $this->querySpec($engine, $pdo, $verify);
            $this->assertScalar($verify, $rows === [] ? null : ($rows[0][0] ?? null));
        } elseif ($mode === 'execute') {
            $affected = $this->executeUpdate($engine, $pdo, $verify);
            if (array_key_exists('rowcount', $verify['expect'] ?? [])) {
                $this->assertSame(
                    (int) $verify['expect']['rowcount'],
                    $affected,
                    'verify[' . $this->label($spec) . ']：受影响行数不符'
                );
            }
        } else {
            $this->assertRows($verify, $this->querySpec($engine, $pdo, $verify));
        }
    }

    /** 事务脚本：BEGIN / COMMIT / ROLLBACK 用 PDO 的事务 API，其余直接 exec。 */
    private function runScript(PDO $pdo, string $sql): void
    {
        foreach ($this->splitScript($sql) as $part) {
            $upper = strtoupper($part);
            if ($upper === 'BEGIN') {
                if (!$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }
                continue;
            }
            if ($upper === 'COMMIT') {
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                continue;
            }
            if ($upper === 'ROLLBACK') {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                continue;
            }
            $pdo->exec($part);
        }
    }

    // ---------- 语句执行辅助 ----------

    private function querySpec(Engine $engine, PDO $pdo, array $spec): array
    {
        if (!empty($spec['expr'])) {
            return $this->queryByExpr($engine, $spec);
        }
        [$sql, $values] = $this->toPositional($spec['sql'], $spec['params'] ?? []);
        return $this->queryRows($pdo, $sql, $values);
    }

    /** 用表达式 API 构造语句（in_expanding：text() 不支持列表展开）。 */
    private function queryByExpr(Engine $engine, array $spec): array
    {
        $expr = $spec['expr'];
        $this->assertSame('in_expanding', $expr['kind'], '未知的 expr kind');
        $table = new Table(
            $expr['table'],
            new MetaData(),
            Column::make($expr['column'], new IntegerType())
        );
        $ref = $table[$expr['column']];
        $values = $spec['params'][$expr['param']] ?? [];
        $statement = select($ref)->selectFrom($table)->where($ref->in((array) $values));
        $result = $engine->connect()->execute($statement);
        $rows = [];
        foreach ($result->all() as $row) {
            $rows[] = array_values((array) $row);
        }
        return $rows;
    }

    private function queryRows(PDO $pdo, string $sql, array $params): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute(array_values($params));
        // 按位置取列：同名列（如 SELECT u.id, o.id）不会被覆盖
        return $statement->fetchAll(PDO::FETCH_NUM);
    }

    private function executeUpdate(Engine $engine, PDO $pdo, array $spec): int
    {
        if (!empty($spec['expr'])) {
            $this->fail('expr 语句不支持 execute 模式：' . $spec['id']);
        }
        [$sql, $values] = $this->toPositional($spec['sql'], $spec['params'] ?? []);
        $statement = $pdo->prepare($sql);
        $statement->execute(array_values($values));
        return $statement->rowCount();
    }

    /**
     * 把 {@code :name} 命名参数改写成 {@code ?} 位置参数。
     *
     * <p>参数值按占位符<b>出现顺序</b>收集 —— 与行为规范 B24 的核心约束一致。</p>
     */
    private function toPositional(string $sql, array $params): array
    {
        if (!is_array($params)) {
            return [$sql, []];
        }
        // 位置参数（列表）原样返回
        if (array_is_list($params)) {
            return [$sql, $params];
        }
        $out = '';
        $values = [];
        $length = strlen($sql);
        $i = 0;
        while ($i < $length) {
            $char = $sql[$i];
            if ($char === "'") {
                $end = $this->endOfQuoted($sql, $i, "'");
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }
            if ($char === ':') {
                if ($i + 1 < $length && $sql[$i + 1] === ':') {
                    $out .= '::';
                    $i += 2;
                    continue;
                }
                $j = $i + 1;
                while ($j < $length && (ctype_alnum($sql[$j]) || $sql[$j] === '_')) {
                    $j++;
                }
                $name = substr($sql, $i + 1, $j - $i - 1);
                if ($name === '') {
                    $out .= $char;
                    $i++;
                    continue;
                }
                $out .= '?';
                $values[] = $params[$name] ?? null;
                $i = $j;
                continue;
            }
            $out .= $char;
            $i++;
        }
        return [$out, $values];
    }

    private function endOfQuoted(string $sql, int $start, string $quote): int
    {
        $i = $start + 1;
        $length = strlen($sql);
        while ($i < $length) {
            if ($sql[$i] === $quote) {
                if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                    $i += 2;
                    continue;
                }
                return $i + 1;
            }
            $i++;
        }
        return $length;
    }

    // ---------- 断言 ----------

    /** 语料方言名 → 方言实现。 */
    private function dialectFor(string $name): Dialect
    {
        return match ($name) {
            'mysql' => new MySqlDialect(),
            'postgresql' => new PostgreSqlDialect(),
            'oracle' => new OracleDialect(),
            'mssql' => new MssqlDialect(),
            default => new SqliteDialect(),
        };
    }

    /** 用表达式 API 构造语句的 SQL（IN 列表展开）。 */
    private function buildExprSql(array $spec): string
    {
        $expr = $spec['expr'];
        $table = new Table(
            $expr['table'],
            new MetaData(),
            Column::make($expr['column'], new IntegerType())
        );
        $ref = $table[$expr['column']];
        $values = (array) ($spec['params'][$expr['param']] ?? []);
        $statement = select($ref)->selectFrom($table)->where($ref->in($values));
        $engine = new Engine('sqlite:///:memory:');
        return $engine->getCompiler()->compile($statement)->sql;
    }

    /** 把 ? 换成方言的原生占位符（编号从 1 开始）。 */
    private function rewritePlaceholders(string $sql, PlaceholderStyle $style): string
    {
        if ($style === PlaceholderStyle::Jdbc) {
            return $sql;
        }
        $out = '';
        $index = 1;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            if ($sql[$i] === '?') {
                $out .= $style->render($index++);
                continue;
            }
            $out .= $sql[$i];
        }
        return $out;
    }

    /** 语句标识（verify 子句没有 id）。 */
    private function label(array $spec): string
    {
        return $spec['id'] ?? 'verify';
    }

    private function assertRows(array $spec, array $actual): void
    {
        $expect = $spec['expect'] ?? [];
        if (array_key_exists('rowcount', $expect)) {
            $this->assertSame((int) $expect['rowcount'], count($actual), $this->label($spec) . '：行数不符');
        }
        $expected = $expect['rows'] ?? [];
        $this->assertCount(count($expected), $actual, $this->label($spec) . '：行数不符');
        foreach ($expected as $index => $row) {
            foreach ((array) $row as $column => $value) {
                $this->assertTrue(
                    $this->valueEquals($actual[$index][$column] ?? null, $value),
                    $this->label($spec) . '：第 ' . $index . ' 行第 ' . $column . ' 列不符，期望='
                        . var_export($value, true) . ' 实际=' . var_export($actual[$index][$column] ?? null, true)
                );
            }
        }
    }

    private function assertScalar(array $spec, mixed $actual): void
    {
        $expected = $spec['expect']['value'] ?? null;
        $this->assertTrue(
            $this->valueEquals($actual, $expected),
            $this->label($spec) . '：标量不符，期望=' . var_export($expected, true) . ' 实际=' . var_export($actual, true)
        );
    }

    /** 数值相等（浮点带容差），否则按字符串比较。 */
    private function valueEquals(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }
        if (is_numeric($actual) && is_numeric($expected)) {
            return abs((float) $actual - (float) $expected)
                <= max(1e-9, abs((float) $expected) * 1e-9);
        }
        if (is_bool($actual) || is_bool($expected)) {
            return (bool) $actual === (bool) $expected;
        }
        return (string) $actual === (string) $expected;
    }

    // ---------- 辅助 ----------

    /** 本机 SQLite 不支持的写法（返回跳过原因）。 */
    private function skipReason(array $spec): ?string
    {
        $sql = (string) ($spec['sql'] ?? '');
        if (stripos($sql, 'CONCAT(') !== false
            && version_compare($this->sqliteVersion(), '3.44.0', '<')) {
            return 'CONCAT 需要 SQLite 3.44+（当前 ' . $this->sqliteVersion() . '）';
        }
        return null;
    }

    private function sqliteVersion(): string
    {
        static $version = null;
        if ($version === null) {
            $pdo = new PDO('sqlite::memory:');
            $version = (string) $pdo->query('SELECT sqlite_version()')->fetchColumn();
        }
        return $version;
    }

    private function statementById(string $id): array
    {
        foreach (self::$statements as $statement) {
            if ($statement['id'] === $id) {
                return $statement;
            }
        }
        $this->fail('找不到语料语句：' . $id);
    }

    private function seedById(string $id): array
    {
        foreach (self::$corpus['seeds'] as $seed) {
            if ($seed['id'] === $id) {
                return $seed;
            }
        }
        $this->fail('找不到 seed：' . $id);
    }

    private function seedIdsFor(array $spec): array
    {
        if (!empty($spec['seeds'])) {
            return $spec['seeds'];
        }
        return array_map(static fn (array $seed): string => $seed['id'], self::$corpus['seeds']);
    }

    /** 按分号切分多语句脚本。 */
    private function splitScript(string $sql): array
    {
        $parts = [];
        foreach (explode(';', $sql) as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '') {
                $parts[] = $trimmed;
            }
        }
        return $parts;
    }
}
