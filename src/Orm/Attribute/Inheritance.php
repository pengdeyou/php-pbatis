<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 继承策略。
 *
 * <pre>{@code
 * #[Entity]
 * #[Table('employees')]
 * #[Inheritance(strategy: 'JOINED')]
 * #[DiscriminatorColumn(name: 'dtype')]
 * class Employee extends Model { ... }
 *
 * #[Entity]
 * #[Table('managers')]
 * #[DiscriminatorValue('manager')]
 * class Manager extends Employee { ... }
 * }</pre>
 */
#[Attribute(Attribute::TARGET_CLASS)]
class Inheritance
{
    /** {@code JOINED}（每类一张表）或 {@code SINGLE_TABLE}（根表 + 鉴别列）。 */
    public function __construct(public string $strategy = 'JOINED')
    {
    }
}
