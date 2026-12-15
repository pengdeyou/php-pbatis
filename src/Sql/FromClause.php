<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Schema\Table;

/** FROM 子句：表或子查询。 */
class FromClause implements SqlElement
{
    public function __construct(
        public readonly Table|Select $source,
        public readonly ?string $alias = null,
    ) {
    }

    public static function of(Table|Select $source, ?string $alias = null): self
    {
        return new self($source, $alias);
    }
}
