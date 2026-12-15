<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/** 函数调用。 */
class FunctionCall implements SqlElement
{
    private ?string $label = null;

    private ?Window $over = null;

    /** @param SqlElement[] $arguments */
    public function __construct(
        public readonly string $name,
        public readonly array $arguments = [],
        public readonly bool $distinct = false,
    ) {
    }

    public static function of(string $name, array $arguments = [], bool $distinct = false): self
    {
        return new self($name, $arguments, $distinct);
    }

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

    /**
     * 追加 OVER 窗口子句（窗口函数）。
     *
     * <pre>{@code
     * $users->salary->sum()->over(Window::of()->partitionBy($users->dept_id));
     * }</pre>
     */
    public function over(Window $window): self
    {
        $copy = clone $this;
        $copy->over = $window;
        return $copy;
    }

    public function getOver(): ?Window
    {
        return $this->over;
    }

    // ---------- 比较（用于 HAVING 等场景） ----------

    public function eq(mixed $value): BinaryExpression
    {
        return new BinaryExpression($this, '=', BindParameter::of($value));
    }

    public function ne(mixed $value): BinaryExpression
    {
        return new BinaryExpression($this, '<>', BindParameter::of($value));
    }

    public function gt(mixed $value): BinaryExpression
    {
        return new BinaryExpression($this, '>', BindParameter::of($value));
    }

    public function ge(mixed $value): BinaryExpression
    {
        return new BinaryExpression($this, '>=', BindParameter::of($value));
    }

    public function lt(mixed $value): BinaryExpression
    {
        return new BinaryExpression($this, '<', BindParameter::of($value));
    }

    public function le(mixed $value): BinaryExpression
    {
        return new BinaryExpression($this, '<=', BindParameter::of($value));
    }

    public function like(string $pattern): BinaryExpression
    {
        return new BinaryExpression($this, 'LIKE', BindParameter::of($pattern));
    }

    public function in(array $values): BinaryExpression
    {
        $list = new ValueList();
        foreach ($values as $value) {
            $list->add($value instanceof SqlElement ? $value : BindParameter::of($value));
        }
        return new BinaryExpression($this, 'IN', $list);
    }
}
