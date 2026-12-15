<?php

declare(strict_types=1);

namespace Pbatis\Types;

use Pbatis\Dialect\Dialect;

/** 二进制大对象（BLOB）。 */
class LargeBinaryType extends AbstractType
{
    public function getName(): string
    {
        return 'BLOB';
    }

    public function getPhpType(): string
    {
        return 'string';
    }

    public function getSqlType(Dialect $dialect): string
    {
        return $dialect->renderBinaryType();
    }

    public function convert(mixed $value): mixed
    {
        return $value === null ? null : (string) $value;
    }

    public function bindValue(\PDOStatement $statement, int $index, mixed $value): void
    {
        if ($value === null) {
            $statement->bindValue($index, null, \PDO::PARAM_NULL);
            return;
        }
        $statement->bindValue($index, (string) $value, \PDO::PARAM_LOB);
    }
}
