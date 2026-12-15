<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/** 值列表（IN / 多值绑定）。 */
class ValueList implements SqlElement
{
    /** @var SqlElement[] */
    private array $values = [];

    public function add(SqlElement $value): void
    {
        $this->values[] = $value;
    }

    /** @return SqlElement[] */
    public function getValues(): array
    {
        return $this->values;
    }
}
