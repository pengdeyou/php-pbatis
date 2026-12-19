<?php

declare(strict_types=1);

namespace Pbatis\Dialect;

use Pbatis\Schema\Column;
use Pbatis\Types\Type;

/** Oracle 方言。 */
class OracleDialect extends Dialect
{
    public function getName(): string
    {
        return 'oracle';
    }

    public function placeholderStyle(): PlaceholderStyle
    {
        return PlaceholderStyle::Oracle;
    }

    public function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function getAutoIncrementClause(): string
    {
        return '';
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function supportsBulkReturning(): bool
    {
        return true;
    }

    public function renderVarchar(int $length): string
    {
        return 'VARCHAR2(' . $length . ')';
    }

    public function renderTextType(): string
    {
        return 'CLOB';
    }

    public function renderJsonType(): string
    {
        return 'CLOB';
    }

    public function renderBooleanType(): string
    {
        return 'NUMBER(1)';
    }

    public function renderBinaryType(): string
    {
        return 'BLOB';
    }

    public function renderArrayType(Type $element): string
    {
        return $this->renderTextType();
    }

    /** Oracle 分页使用 OFFSET ... FETCH NEXT。 */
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

    public function renderDropIndex(string $tableName, string $indexName): string
    {
        return 'DROP INDEX ' . $this->quoteIdentifier($indexName);
    }

    /** Oracle 支持存储过程（PL/SQL 块调用）。 */
    public function supportsProcedureCall(): bool
    {
        return true;
    }

    /** Oracle 未定型参数按字符处理，过程参数必须显式 CAST。 */
    public function requiresCastInProcedureParams(): bool
    {
        return true;
    }

    /** Oracle 没有 INTEGER 类型，用 NUMBER。 */
    public function renderIntegerType(): string
    {
        return 'NUMBER';
    }

    /** Oracle 存储过程用 PL/SQL 块调用。 */
    public function renderProcedureCall(string $name, array $placeholders): string
    {
        return 'BEGIN ' . $this->quoteIdentifier($name) . '(' . implode(', ', $placeholders) . '); END;';
    }

    /** Oracle 标量函数需要 FROM dual。 */
    public function renderFunctionCall(string $name, array $placeholders): string
    {
        return 'SELECT ' . $this->quoteIdentifier($name) . '(' . implode(', ', $placeholders) . ') FROM dual';
    }

    /** Oracle 表函数要用 TABLE() 包一层。 */
    public function renderTableFunctionCall(string $name, array $placeholders): string
    {
        return 'SELECT * FROM TABLE(' . $this->quoteIdentifier($name) . '(' . implode(', ', $placeholders) . '))';
    }

    /** Oracle 没有 information_schema，用 user_tables 判断表是否存在（标识符大写）。 */
    public function tableExistsSql(): string
    {
        return 'SELECT COUNT(*) FROM user_tables WHERE table_name = UPPER(?)';
    }

    /** Oracle 用 user_indexes 判断索引是否存在（标识符大写）。 */
    public function indexExistsSql(): string
    {
        return 'SELECT COUNT(*) FROM user_indexes WHERE index_name = UPPER(?)';
    }

    /** Oracle 新增列用括号包裹，不支持 COLUMN 关键字。 */
    public function renderAddColumn(string $table, Column $column): array
    {
        return ['ALTER TABLE ' . $this->quoteIdentifier($table)
            . ' ADD (' . $this->renderColumnDefinition($column) . ')'];
    }

    /** Oracle 修改列用括号包裹。 */
    public function renderAlterColumn(string $table, string $column, ?Column $definition): array
    {
        if ($definition === null) {
            return [];
        }
        return ['ALTER TABLE ' . $this->quoteIdentifier($table)
            . ' MODIFY (' . $this->renderColumnDefinition($definition) . ')'];
    }
}
