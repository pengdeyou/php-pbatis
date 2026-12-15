<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Schema\Table;

/** JOIN 子句。 */
class JoinClause implements SqlElement
{
    public const INNER = 'INNER';
    public const LEFT = 'LEFT';
    public const RIGHT = 'RIGHT';
    public const FULL = 'FULL';

    public function __construct(
        public readonly Table|Select $target,
        public readonly ?SqlElement $on = null,
        public readonly string $type = self::INNER,
        public readonly ?string $alias = null,
    ) {
    }
}
