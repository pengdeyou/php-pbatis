<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Engine;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Schema\Column;
use Pbatis\Schema\MetaData;
use Pbatis\Schema\Table;
use Pbatis\Sql\Insert;
use Pbatis\Sql\Literal;
use Pbatis\Sql\Select;
use Pbatis\Types\StringType;

/**
 * 迁移执行器：版本化、结构可审查、破坏性变更受保护。
 *
 * <p>流程与 jBatis 的 SchemaMigrator 一致：</p>
 * <ol>
 *   <li>{@see plan()} —— 查看待应用的迁移</li>
 *   <li>{@see toScript()} —— 导出 SQL 脚本供人工审查</li>
 *   <li>{@see apply()} —— 在事务里执行并登记版本</li>
 * </ol>
 *
 * <p>已应用的版本记录在版本表（默认 {@code pbatis_schema_version}）里，
 * 因此可以反复执行而不会重复应用。</p>
 *
 * <pre>{@code
 * $runner = new MigrationRunner($engine, [
 *     Migration::make('20260101_001', '加昵称列', [
 *         new AddColumn('users', Column::make('nickname', new StringType(50))),
 *     ]),
 * ]);
 * echo $runner->toScript();      // 先看看要执行什么
 * $runner->apply();              // 再执行
 * }</pre>
 */
final class MigrationRunner
{
    /** @var Migration[] */
    private array $migrations = [];

    public function __construct(
        private Engine $engine,
        array $migrations = [],
        private string $versionTable = 'pbatis_schema_version',
        private bool $allowDestructive = false,
    ) {
        foreach ($migrations as $migration) {
            $this->add($migration);
        }
    }

    /** 追加一个迁移。 */
    public function add(Migration $migration): self
    {
        $this->migrations[] = $migration;
        return $this;
    }

    /** 放行破坏性变更（默认拒绝执行）。 */
    public function allowDestructive(bool $allow = true): self
    {
        $this->allowDestructive = $allow;
        return $this;
    }

    /** 版本表名。 */
    public function getVersionTable(): string
    {
        return $this->versionTable;
    }

    /** 已应用的版本号（升序）。 */
    public function appliedVersions(): array
    {
        $this->ensureVersionTable();
        $connection = $this->engine->connect();
        try {
            $table = new Table($this->versionTable);
            $rows = $connection->execute(
                (new Select())->select($table->version)->selectFrom($table)->orderBy($table->version->asc())
            )->all();
            return array_map(static fn (array $row): string => (string) $row['version'], $rows);
        } finally {
            $connection->close();
        }
    }

    /** 待应用的迁移（按版本号升序）。 */
    public function pending(): array
    {
        $applied = $this->appliedVersions();
        $pending = array_values(array_filter(
            $this->migrations,
            static fn (Migration $m): bool => !in_array($m->version, $applied, true)
        ));
        usort($pending, static fn (Migration $a, Migration $b): int => strcmp($a->version, $b->version));
        return $pending;
    }

    /** 迁移计划（人类可读）。 */
    public function plan(): string
    {
        $lines = [];
        foreach ($this->pending() as $migration) {
            $lines[] = sprintf(
                '%s  %s%s',
                $migration->version,
                $migration->description,
                $migration->isDestructive() ? '  [破坏性]' : ''
            );
        }
        return $lines === [] ? '（没有待应用的迁移）' : implode(PHP_EOL, $lines);
    }

    /** 待应用迁移的 SQL 脚本（供人工审查 / 交给 DBA 执行）。 */
    public function toScript(): string
    {
        $dialect = $this->engine->getDialect();
        $blocks = [];
        foreach ($this->pending() as $migration) {
            $script = $migration->toScript($dialect);
            $blocks[] = sprintf(
                "-- %s %s%s\n%s",
                $migration->version,
                $migration->description,
                $migration->isDestructive() ? ' [破坏性]' : '',
                $script === '' ? '-- （无变更）' : $script
            );
        }
        return $blocks === [] ? '' : implode(";\n\n", $blocks) . ";\n";
    }

    /**
     * 应用所有待执行迁移。
     *
     * @return int 应用的迁移数量
     */
    public function apply(): int
    {
        $this->ensureVersionTable();
        $pending = $this->pending();
        if ($pending === []) {
            return 0;
        }

        $destructive = array_values(array_filter(
            $pending,
            static fn (Migration $m): bool => $m->isDestructive()
        ));
        if ($destructive !== [] && !$this->allowDestructive) {
            $versions = array_map(static fn (Migration $m): string => $m->version, $destructive);
            throw PbatisException::argumentError(
                '存在破坏性迁移，已拒绝执行（版本：' . implode(', ', $versions)
                . '）。确认无误后调用 allowDestructive(true) 放行。');
        }

        $dialect = $this->engine->getDialect();
        $connection = $this->engine->connect();
        try {
            foreach ($pending as $migration) {
                // 逐条自动提交：DDL 在 MySQL 本就不可回滚；PostgreSQL 上
                // PDO 的 prepare / DDL 组合会污染事务状态（COMMIT 被静默
                // 当作 ROLLBACK），因此迁移不在单个事务里执行。
                foreach ($migration->changes as $change) {
                    foreach ($change->toSql($dialect) as $sql) {
                        $connection->execute(new Literal($sql));
                    }
                }
                $this->record_version($connection, $migration);
            }
        } finally {
            $connection->close();
        }
        return count($pending);
    }

    /**
     * 回滚最近应用的迁移。
     *
     * @param int $steps 回滚几步
     * @return int 回滚的迁移数量
     */
    public function rollback(int $steps = 1): int
    {
        $this->ensureVersionTable();
        $applied = $this->appliedVersions();
        if ($applied === []) {
            return 0;
        }
        $targets = array_slice(array_reverse($applied), 0, max(1, $steps));
        $dialect = $this->engine->getDialect();

        $connection = $this->engine->connect();
        try {
            foreach ($targets as $version) {
                $migration = $this->find($version);
                if ($migration === null) {
                    throw PbatisException::argumentError(
                        '找不到版本 ' . $version . ' 对应的迁移定义，无法回滚');
                }
                if (!$migration->isReversible()) {
                    throw PbatisException::argumentError(
                        '迁移 ' . $version . ' 没有定义回滚操作');
                }
                foreach ($migration->downChanges as $change) {
                    foreach ($change->toSql($dialect) as $sql) {
                        $connection->execute(new Literal($sql));
                    }
                }
                $table = new Table($this->versionTable);
                $connection->execute(
                    (new \Pbatis\Sql\Delete($table))->where($table->version->eq($version))
                );
            }
        } finally {
            $connection->close();
        }
        return count($targets);
    }

    /** 确保版本表存在（幂等）。 */
    public function ensureVersionTable(): void
    {
        $schema = new MetaData();
        $table = new Table(
            $this->versionTable,
            $schema,
            Column::make('version', new StringType(64), ['primary_key' => true, 'nullable' => false]),
            Column::make('description', new StringType(255)),
            Column::make('applied_at', new StringType(32)),
        );
        $schema->createAll($this->engine);
    }

    /** 登记已应用的版本。 */
    private function record_version(\Pbatis\Connection $connection, Migration $migration): void
    {
        $table = new Table($this->versionTable);
        $connection->execute(
            (new Insert($table))->values([
                'version' => $migration->version,
                'description' => $migration->description,
                'applied_at' => date('Y-m-d H:i:s'),
            ])
        );
    }

    /** 按版本号找迁移定义。 */
    private function find(string $version): ?Migration
    {
        foreach ($this->migrations as $migration) {
            if ($migration->version === $version) {
                return $migration;
            }
        }
        return null;
    }
}
