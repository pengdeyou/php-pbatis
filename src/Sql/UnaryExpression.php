<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/** 一元表达式：{@code NOT x}（前缀）或 {@code x IS NULL}（后缀）。 */
class UnaryExpression implements SqlElement
{
    public function __construct(
        public readonly string $operator,
        public readonly SqlElement $operand,
        public readonly bool $postfix = false,
    ) {
    }

    public static function not(SqlElement $operand): self
    {
        return new self('NOT', $operand);
    }

    /** 后缀形式：{@code IS NULL} / {@code IS NOT NULL}。 */
    public static function postfix(string $operator, SqlElement $operand): self
    {
        return new self($operator, $operand, true);
    }
}
