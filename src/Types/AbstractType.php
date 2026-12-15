<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/**
 * 类型基类：提供默认实现，子类按需覆盖。
 */
abstract class AbstractType implements Type
{
    public function getPhpType(): string
    {
        return 'mixed';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $this->getName();
    }

    public function convert(mixed $value): mixed
    {
        return $value;
    }

    public function fetch(mixed $value): mixed
    {
        return $value;
    }

    public function bindValue(\PDOStatement $statement, int $index, mixed $value): void
    {
        if ($value === null) {
            $statement->bindValue($index, null, \PDO::PARAM_NULL);
            return;
        }
        $statement->bindValue($index, $value);
    }
}
