<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/** CASE 表达式。 */
class CaseExpression implements SqlElement
{
    /** @var array<int, array{0: SqlElement, 1: SqlElement}> 条件与结果 */
    private array $whens = [];

    private ?SqlElement $elseValue = null;
    private ?SqlElement $operand = null;
    private ?string $label = null;

    public static function of(): self
    {
        return new self();
    }

    /** 简单 CASE：{@code CASE x WHEN 1 THEN ...}。 */
    /** @deprecated 用 {@see caseOf()} 代替。 */
    public function case_of(mixed ...$args): self
    {
        return $this->caseOf(...$args);
    }

    public function caseOf(SqlElement $operand): self
    {
        $copy = clone $this;
        $copy->operand = $operand;
        $copy->whens = $this->whens;
        $copy->elseValue = $this->elseValue;
        return $copy;
    }

    /** 搜索 CASE：{@code CASE WHEN cond THEN ...}。 */
    public function when(SqlElement $condition, SqlElement $result): self
    {
        $copy = clone $this;
        $copy->whens = $this->whens;
        $copy->whens[] = [$condition, $result];
        $copy->elseValue = $this->elseValue;
        return $copy;
    }

    public function otherwise(SqlElement $value): self
    {
        $copy = clone $this;
        $copy->whens = $this->whens;
        $copy->elseValue = $value;
        return $copy;
    }

    public function getWhens(): array
    {
        return $this->whens;
    }

    public function getElseValue(): ?SqlElement
    {
        return $this->elseValue;
    }

    public function getOperand(): ?SqlElement
    {
        return $this->operand;
    }

    /** 设置别名（AS）。 */
    public function label(string $label): self
    {
        $copy = clone $this;
        $copy->label = $label;
        return $copy;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }
}
