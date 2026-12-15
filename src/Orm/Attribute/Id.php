<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/** 主键标记（需与 {@see Column} 同时使用）。 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class Id
{
}
