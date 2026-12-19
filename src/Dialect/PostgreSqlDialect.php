<?php

declare(strict_types=1);

namespace Pbatis\Dialect;

use Pbatis\Schema\Column;
use Pbatis\Types\Type;

/** PostgreSQL 方言。 */
class PostgreSqlDialect extends Dialect
{
    public function getName(): string
    {
        return 'postgresql';
    }

    public function placeholderStyle(): PlaceholderStyle
    {
        return PlaceholderStyle::PostgreSql;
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

    /** PostgreSQL 对未定型参数按 text 推断，CASE 分支需显式转换。 */
    public function requiresCastInCase(): bool
    {
        return true;
    }

    public function supportsUpsert(): bool
    {
        return true;
    }

    public function supportsUpdateFrom(): bool
    {
        return true;
    }

    public function renderVarchar(int $length): string
    {
        return 'VARCHAR(' . $length . ')';
    }

    public function renderJsonType(): string
    {
        return 'JSONB';
    }

    public function renderBooleanType(): string
    {
        return 'BOOLEAN';
    }

    public function renderBinaryType(): string
    {
        return 'BYTEA';
    }

    /** PostgreSQL 无 DATETIME 类型。 */
    public function renderDateTimeType(): string
    {
        return 'TIMESTAMP';
    }

    /** PostgreSQL 的双精度浮点写作 DOUBLE PRECISION。 */
    public function renderDoubleType(): string
    {
        return 'DOUBLE PRECISION';
    }

    public function renderArrayType(Type $element): string
    {
        return $element->getSqlType($this) . '[]';
    }

    /** BIGSERIAL：PostgreSQL 的 SERIAL 是类型本身。 */
    public function renderAutoIncrementType(string $baseType): string
    {
        return str_contains($baseType, 'BIGINT') ? 'BIGSERIAL' : 'SERIAL';
    }

    /** PostgreSQL 11+ 支持 {@code CALL proc(?)}。 */
    public function supportsProcedureCall(): bool
    {
        return true;
    }

    /** PostgreSQL 未定型参数按 text 推断，过程参数必须显式 CAST。 */
    public function requiresCastInProcedureParams(): bool
    {
        return true;
    }

    /** PostgreSQL 的索引目录是 pg_indexes（information_schema.statistics 是 MySQL 的）。 */
    public function indexExistsSql(): string
    {
        return 'SELECT COUNT(*) FROM pg_indexes WHERE indexname = ?';
    }

    /**
     * PostgreSQL 改列要拆成两条：改类型 + 改可空。
     *
     * <p>PostgreSQL 不接受完整的列定义（{@code ALTER COLUMN c "c" TYPE ...} 是非法语法）。</p>
     */
    public function renderAlterColumn(string $table, string $column, ?Column $definition): array
    {
        if ($definition === null) {
            return [];
        }
        $prefix = 'ALTER TABLE ' . $this->quoteIdentifier($table)
            . ' ALTER COLUMN ' . $this->quoteIdentifier($column);
        $sqls = [];
        if ($definition->type !== null) {
            $sqls[] = $prefix . ' TYPE ' . $definition->type->getSqlType($this);
        }
        if (!$definition->nullable) {
            $sqls[] = $prefix . ' SET NOT NULL';
        } elseif ($definition->default === null && $definition->serverDefault === null) {
            $sqls[] = $prefix . ' DROP NOT NULL';
        }
        return $sqls;
    }
}
