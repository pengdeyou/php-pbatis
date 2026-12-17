<?php

declare(strict_types=1);

namespace Pbatis\Sql;

use Pbatis\Schema\Table;

/** DELETE 语句。 */
class Delete implements SqlElement
{
    public ?ClauseList $where = null;

    /**
     * 是否允许「无 WHERE 的全表操作」。
     *
     * <p>默认 false —— 编译器会阻止无 WHERE 的 UPDATE / DELETE。
     * 分片会话在**显式广播**到全部分片时会置为 true（有意的全分片操作）。</p>
     */
    public bool $allowFullTable = false;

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
