<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Dialect\Dialect;
use Pbatis\Schema\Index;

/** 新建索引（非破坏性）。 */
final class CreateIndex extends Change
{
    public function __construct(
        public readonly string $table,
        public readonly Index $index,
    ) {
    }

    public function isDestructive(): bool
    {
        return false;
    }

    public function toSql(Dialect $dialect): array
    {
        return $dialect->renderCreateIndex($this->table, $this->index->name, $this->index->columns, $this->index->unique);
    }
}
