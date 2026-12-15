<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Types\Type;

/** BETWEEN 表达式。 */
class BetweenExpression implements SqlElement
{
    public function __construct(
        public readonly SqlElement $operand,
        public readonly mixed $low,
        public readonly mixed $high,
        public readonly bool $negate = false,
        public readonly ?Type $type = null,
    ) {
    }

    public function getLow(): SqlElement
    {
        return $this->low instanceof SqlElement ? $this->low : BindParameter::of($this->low, $this->type);
    }

    public function getHigh(): SqlElement
    {
        return $this->high instanceof SqlElement ? $this->high : BindParameter::of($this->high, $this->type);
    }
}
