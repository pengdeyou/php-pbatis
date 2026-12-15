<?php

declare(strict_types=1);

namespace Pbatis;

/**
 * 执行结果。
 *
 * <p>对应 PyBatis 的 {@code Result}：既可取关联数组，也可取属性访问的行对象。</p>
 */
class Result
{
    /** @param string[] $columnNames 列名 */
    public function __construct(
        private array $columnNames = [],
        private array $rows = [],
        private int $rowCount = 0,
        private mixed $lastInsertId = null,
    ) {
    }

    /** 列名。 */
    public function getColumnNames(): array
    {
        return $this->columnNames;
    }

    /** 全部行（关联数组）。 */
    public function all(): array
    {
        return $this->rows;
    }

    /** 全部行（行对象，支持属性访问）。 */
    public function objects(): array
    {
        return array_map(static fn (array $row) => new Row($row), $this->rows);
    }

    /** 第一行（关联数组）。 */
    public function first(): ?array
    {
        return $this->rows[0] ?? null;
    }

    /** 第一行（行对象）。 */
    /** @deprecated 用 {@see firstObject()} 代替。 */
    public function first_object(mixed ...$args): ?Row
    {
        return $this->firstObject(...$args);
    }

    public function firstObject(): ?Row
    {
        $row = $this->first();
        return $row === null ? null : new Row($row);
    }

    /** 唯一一行（多行时抛错）。 */
    public function one(): ?array
    {
        if (count($this->rows) > 1) {
            throw new \Pbatis\Orm\Exception\PbatisException(
                '期望一行，实际返回 ' . count($this->rows) . ' 行');
        }
        return $this->first();
    }

    /** 唯一一行（行对象）。 */
    /** @deprecated 用 {@see oneObject()} 代替。 */
    public function one_object(mixed ...$args): ?Row
    {
        return $this->oneObject(...$args);
    }

    public function oneObject(): ?Row
    {
        $row = $this->one();
        return $row === null ? null : new Row($row);
    }

    /** 第一列的第一个值。 */
    public function scalar(): mixed
    {
        $row = $this->first();
        if ($row === null) {
            return null;
        }
        return reset($row);
    }

    /** 影响行数。 */
    public function rowCount(): int
    {
        return $this->rowCount;
    }

    /** 自增主键（INSERT 后有效）。 */
    /** @deprecated 用 {@see lastInsertId()} 代替。 */
    public function last_insert_id(mixed ...$args): mixed
    {
        return $this->lastInsertId(...$args);
    }

    public function lastInsertId(): mixed
    {
        return $this->lastInsertId;
    }
}
