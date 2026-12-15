<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/** 标记一个类为实体。 */
#[Attribute(Attribute::TARGET_CLASS)]
class Entity
{
}
