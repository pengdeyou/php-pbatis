<?php

declare(strict_types=1);

namespace Pbatis\Schema;

use Pbatis\Dialect\Dialect;

/** DDL 生成器：把表定义渲染成建表 / 删表语句。 */
class DdlBuilder
{
    public function __construct(private Dialect $dialect)
    {
    }

    /** CREATE TABLE 语句。 */
    /** @deprecated 用 {@see createTable()} 代替。 */
    public function create_table(mixed ...$args): string
    {
        return $this->createTable(...$args);
    }

    public function createTable(Table $table): string
    {
        $quote = fn (string $name) => $this->dialect->quoteIdentifier($name);

        // 先解析主键信息：复合主键不能再逐列内联 PRIMARY KEY
        $primaryKeys = [];
        foreach ($table->getColumns() as $column) {
            if ($column->primaryKey) {
                $primaryKeys[] = $column->name;
            }
        }

        $hasCompositePrimaryKey = count($primaryKeys) > 1;
        $parts = [];
        foreach ($table->getColumns() as $column) {
            $parts[] = $this->column_sql($column, $hasCompositePrimaryKey);
        }

        // 单列主键内联在列定义上；复合主键才用表级约束
        if ($hasCompositePrimaryKey) {
            $parts[] = 'PRIMARY KEY (' . implode(', ', array_map($quote, $primaryKeys)) . ')';
        }
        foreach ($table->getUniqueConstraints() as $constraint) {
            $sql = 'UNIQUE (' . implode(', ', array_map($quote, $constraint->columns)) . ')';
            if ($constraint->name !== null) {
                $sql .= ' CONSTRAINT ' . $quote($constraint->name);
            }
            $parts[] = $sql;
        }
        foreach ($table->getCheckConstraints() as $constraint) {
            $sql = 'CHECK (' . $constraint->sqltext . ')';
            if ($constraint->name !== null) {
                $sql = 'CONSTRAINT ' . $quote($constraint->name) . ' ' . $sql;
            }
            $parts[] = $sql;
        }
        foreach ($table->getColumns() as $column) {
            $foreignKey = $column->foreignKey;
            if ($foreignKey === null) {
                continue;
            }
            $sql = 'FOREIGN KEY (' . $quote($column->name) . ') REFERENCES '
                . $quote($foreignKey->targetTable) . ' (' . $quote($foreignKey->targetColumn) . ')';
            if ($foreignKey->onDelete !== null) {
                $sql .= ' ON DELETE ' . $foreignKey->onDelete;
            }
            if ($foreignKey->onUpdate !== null) {
                $sql .= ' ON UPDATE ' . $foreignKey->onUpdate;
            }
            $parts[] = $sql;
        }

        return 'CREATE TABLE ' . $quote($table->getName()) . " (\n  " . implode(",\n  ", $parts) . "\n)";
    }

    /** 单列定义（渲染逻辑在方言层，便于迁移复用）。 */
    private function column_sql(Column $column, bool $hasCompositePrimaryKey = false): string
    {
        return $this->dialect->renderColumnDefinition($column, $hasCompositePrimaryKey);
    }

    /** CREATE INDEX 语句。 */
    /** @deprecated 用 {@see createIndex()} 代替。 */
    public function create_index(mixed ...$args): string
    {
        return $this->createIndex(...$args);
    }

    public function createIndex(Table $table, Index $index): string
    {
        $quote = fn (string $name) => $this->dialect->quoteIdentifier($name);
        return 'CREATE ' . ($index->unique ? 'UNIQUE ' : '') . 'INDEX ' . $quote($index->name)
            . ' ON ' . $quote($table->getName())
            . ' (' . implode(', ', array_map($quote, $index->columns)) . ')';
    }

    /** DROP TABLE 语句。 */
    /** @deprecated 用 {@see dropTable()} 代替。 */
    public function drop_table(mixed ...$args): string
    {
        return $this->dropTable(...$args);
    }

    public function dropTable(Table $table): string
    {
        return 'DROP TABLE IF EXISTS ' . $this->dialect->quoteIdentifier($table->getName());
    }
}
