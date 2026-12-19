<?php

declare(strict_types=1);

namespace Pbatis\Dialect;

use Pbatis\Schema\Column;
use Pbatis\Types\Type;

/** Microsoft SQL Server 方言。 */
class MssqlDialect extends Dialect
{
    public function getName(): string
    {
        return 'mssql';
    }

    public function placeholderStyle(): PlaceholderStyle
    {
        return PlaceholderStyle::Mssql;
    }

    public function quoteIdentifier(string $name): string
    {
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    public function getAutoIncrementClause(): string
    {
        return 'IDENTITY';
    }

    public function renderVarchar(int $length): string
    {
        return 'NVARCHAR(' . $length . ')';
    }

    public function renderTextType(): string
    {
        return 'NVARCHAR(MAX)';
    }

    public function renderJsonType(): string
    {
        return 'NVARCHAR(MAX)';
    }

    public function renderBooleanType(): string
    {
        return 'BIT';
    }

    public function renderBinaryType(): string
    {
        return 'VARBINARY(MAX)';
    }

    public function renderArrayType(Type $element): string
    {
        return 'NVARCHAR(MAX)';
    }

    /** SQL Server 分页：OFFSET ... FETCH NEXT（必须带 ORDER BY）。 */
    public function getLimitClause(?int $limit, ?int $offset): string
    {
        if ($limit === null && $offset === null) {
            return '';
        }
        $sql = ' OFFSET ' . ($offset ?? 0) . ' ROWS';
        if ($limit !== null) {
            $sql .= ' FETCH NEXT ' . $limit . ' ROWS ONLY';
        }
        return $sql;
    }

    /** SQL Server 没有 INTEGER 类型，用 INT。 */
    public function renderIntegerType(): string
    {
        return 'INT';
    }

    /** SQL Server 支持存储过程（{@code EXEC sp ?, ?}）。 */
    public function supportsProcedureCall(): bool
    {
        return true;
    }

    /** SQL Server 的 EXEC 参数用逗号分隔。 */
    public function renderProcedureCall(string $name, array $placeholders): string
    {
        return 'EXEC ' . $this->quoteIdentifier($name) . ' ' . implode(', ', $placeholders);
    }

    /** SQL Server 的索引目录是 sys.indexes。 */
    public function indexExistsSql(): string
    {
        return 'SELECT COUNT(*) FROM sys.indexes WHERE name = ?';
    }

    /** SQL Server 新增列不带 COLUMN 关键字。 */
    public function renderAddColumn(string $table, Column $column): array
    {
        return ['ALTER TABLE ' . $this->quoteIdentifier($table)
            . ' ADD ' . $this->renderColumnDefinition($column)];
    }

    /** SQL Server 修改列用 ALTER COLUMN。 */
    public function renderAlterColumn(string $table, string $column, ?Column $definition): array
    {
        if ($definition === null) {
            return [];
        }
        return ['ALTER TABLE ' . $this->quoteIdentifier($table)
            . ' ALTER COLUMN ' . $this->renderColumnDefinition($definition)];
    }
}
