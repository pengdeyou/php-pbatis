<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Schema\Table;

/** DELETE 语句。 */
class Delete implements SqlElement
{
    public ?ClauseList $where = null;

    /** @var SqlElement[] */
    public array $returning = [];

    public function __construct(public readonly Table $table)
    {
    }

    /** WHERE 条件（多次调用按 AND 追加）。 */
    public function where(SqlElement ...$conditions): self
    {
        foreach ($conditions as $condition) {
            $this->where = $this->where === null ? ClauseList::of($condition) : $this->where->and($condition);
        }
        return $this;
    }

    public function returning(SqlElement ...$expressions): self
    {
        foreach ($expressions as $expression) {
            $this->returning[] = $expression;
        }
        return $this;
    }
}
