<?php

declare(strict_types=1);

namespace Pbatis\Dialect;

use Pbatis\Types\Type;

/** MySQL / MariaDB 方言。 */
class MySqlDialect extends Dialect
{
    public function getName(): string
    {
        return 'mysql';
    }

    public function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function getAutoIncrementClause(): string
    {
        return 'AUTO_INCREMENT';
    }

    public function supportsUpsert(): bool
    {
        return true;
    }

    public function renderVarchar(int $length): string
    {
        // MySQL 不接受无长度的 VARCHAR
        return 'VARCHAR(' . $length . ')';
    }

    public function renderJsonType(): string
    {
        return 'JSON';
    }

    public function renderNumeric(int $precision, int $scale): string
    {
        return 'DECIMAL(' . $precision . ', ' . $scale . ')';
    }

    public function renderBinaryType(): string
    {
        return 'BLOB';
    }

    public function renderArrayType(Type $element): string
    {
        return 'JSON';
    }

    /** MySQL 支持存储过程（{@code CALL sp(?)}）。 */
    public function supportsProcedureCall(): bool
    {
        return true;
    }
}
