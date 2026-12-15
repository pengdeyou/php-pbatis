<?php

declare(strict_types=1);

namespace Pbatis\Schema\Migration;

use Pbatis\Dialect\Dialect;

/**
 * 一次结构迁移。
 *
 * <p>版本号建议用零填充的可排序字符串（{@code 20260101_001}），
 * 执行时按版本号升序应用。</p>
 *
 * <pre>{@code
 * Migration::make('20260101_001', '给用户表加昵称', [
 *     new AddColumn('users', Column::make('nickname', new StringType(50))),
 * ]);
 * }</pre>
 */
final class Migration
{
    /**
     * @param Change[] $changes 正向变更
     * @param Change[] $downChanges 回滚变更（留空表示该迁移不可回滚）
     */
    public function __construct(
        public readonly string $version,
        public readonly string $description,
        public readonly array $changes = [],
        public readonly array $downChanges = [],
    ) {
    }

    /**
     * @param Change[] $changes
     * @param Change[] $downChanges
     */
    public static function make(
        string $version,
        string $description,
        array $changes = [],
        array $downChanges = [],
    ): self {
        return new self($version, $description, $changes, $downChanges);
    }

    /** 是否包含破坏性变更（删列 / 改类型）。 */
    public function isDestructive(): bool
    {
        foreach ($this->changes as $change) {
            if ($change->isDestructive()) {
                return true;
            }
        }
        return false;
    }

    /** 正向 SQL 脚本。 */
    public function toScript(Dialect $dialect): string
    {
        return $this->render_script($this->changes, $dialect);
    }

    /** 回滚 SQL 脚本。 */
    public function toDownScript(Dialect $dialect): string
    {
        return $this->render_script($this->downChanges, $dialect);
    }

    /** 是否可回滚。 */
    public function isReversible(): bool
    {
        return $this->downChanges !== [];
    }

    /** @param Change[] $changes */
    private function render_script(array $changes, Dialect $dialect): string
    {
        $lines = [];
        foreach ($changes as $change) {
            foreach ($change->toSql($dialect) as $sql) {
                $lines[] = $sql;
            }
        }
        return implode(";\n", $lines);
    }
}
