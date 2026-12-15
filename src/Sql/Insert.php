<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Schema\Table;

/** INSERT 语句。 */
class Insert implements SqlElement
{
    /** @var string[] */
    public array $columns = [];

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    /** @var SqlElement[] */
    public array $returning = [];

    /** UPSERT 冲突列。 */
    public array $conflictColumns = [];

    /** UPSERT 冲突时更新的列（空表示更新全部非冲突列）。 */
    public array $updateColumns = [];

    /** @var Select|null INSERT ... SELECT 的来源。 */
    public ?Select $selectFrom = null;

    public function __construct(public readonly Table $table)
    {
    }

    /**
     * 设置插入值。
     *
     * <p>支持三种形式：单行关联数组、多行数组（批量）、{@code null}（配合 {@code select()}）。</p>
     */
    public function values(?array $values): self
    {
        if ($values === null) {
            return $this;
        }
        if ($values === []) {
            return $this;
        }
        if (array_is_list($values) && is_array($values[0] ?? null)) {
            foreach ($values as $row) {
                $this->rows[] = $row;
            }
            return $this;
        }
        $this->rows[] = $values;
        return $this;
    }

    /** INSERT ... SELECT。 */
    public function select(Select $query): self
    {
        $this->selectFrom = $query;
        return $this;
    }

    /** RETURNING 子句。 */
    public function returning(SqlElement ...$expressions): self
    {
        foreach ($expressions as $expression) {
            $this->returning[] = $expression;
        }
        return $this;
    }

    /** UPSERT：冲突时更新指定列。 */
    /** @deprecated 用 {@see onConflictDoUpdate()} 代替。 */
    public function on_conflict_do_update(mixed ...$args): self
    {
        return $this->onConflictDoUpdate(...$args);
    }

    public function onConflictDoUpdate(array $conflictColumns, array $updateColumns = []): self
    {
        if ($conflictColumns === []) {
            throw new \Pbatis\Orm\Exception\PbatisException('UPSERT 必须指定冲突列');
        }
        $this->conflictColumns = $conflictColumns;
        $this->updateColumns = $updateColumns;
        return $this;
    }

    /** MySQL：ON DUPLICATE KEY UPDATE。 */
    /** @deprecated 用 {@see onDuplicateKeyUpdate()} 代替。 */
    public function on_duplicate_key_update(mixed ...$args): self
    {
        return $this->onDuplicateKeyUpdate(...$args);
    }

    public function onDuplicateKeyUpdate(array $updateColumns = []): self
    {
        return $this->onConflictDoUpdate([], $updateColumns);
    }
}
