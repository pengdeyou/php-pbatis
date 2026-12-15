<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/** 布尔（BOOLEAN）。 */
class BooleanType extends AbstractType
{
    public function getName(): string
    {
        return 'BOOLEAN';
    }

    public function getPhpType(): string
    {
        return 'bool';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderBooleanType();
    }

    public function convert(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 't', 'y', 'yes'], true);
        }
        return (bool) $value;
    }

    public function fetch(mixed $value): mixed
    {
        return $this->convert($value);
    }

    public function bindValue(\PDOStatement $statement, int $index, mixed $value): void
    {
        $statement->bindValue($index, $this->convert($value), \PDO::PARAM_BOOL);
    }
}
