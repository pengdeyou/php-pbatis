<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/** 字面量 SQL 片段（不参数化）。 */
class Literal implements SqlElement
{
    private ?string $label = null;

    public function __construct(public readonly string $text)
    {
    }

    public static function of(string $text): self
    {
        return new self($text);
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
