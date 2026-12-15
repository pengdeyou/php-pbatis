<?php

declare(strict_types=1);

namespace Pbatis\Sql;

/** 编译后的语句：SQL 文本 + 绑定参数。 */
class CompiledStatement
{
    /** @param array<int, BindParameter> $params */
    public function __construct(
        public readonly string $sql,
        public readonly array $params = [],
    ) {
    }

    /** @return array<int, mixed> 裸值列表 */
    public function getValues(): array
    {
        return array_map(static fn (BindParameter $p) => $p->value, $this->params);
    }
}
