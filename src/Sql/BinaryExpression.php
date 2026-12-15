<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Types\Type;

/** 二元表达式：{@code left op right}。 */
class BinaryExpression implements SqlElement
{
    private ?string $label = null;

    public function __construct(
        public readonly SqlElement $left,
        public readonly string $operator,
        public readonly SqlElement $right,
        public readonly bool $negate = false,
    ) {
    }

    public static function of(SqlElement $left, string $operator, mixed $right, ?Type $type = null): self
    {
        $rightElement = $right instanceof SqlElement ? $right : BindParameter::of($right, $type);
        return new self($left, $operator, $rightElement);
    }

    /** 取反（NOT）。 */
    public function negate(): self
    {
        return new self($this->left, $this->operator, $this->right, !$this->negate);
    }

    /** 设置别名（{@code AS}）。 */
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
