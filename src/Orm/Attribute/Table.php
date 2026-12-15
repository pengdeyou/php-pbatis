<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/** 表名。 */
#[Attribute(Attribute::TARGET_CLASS)]
class Table
{
    public function __construct(public string $name)
    {
    }
}
