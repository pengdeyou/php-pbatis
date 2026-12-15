<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/** 鉴别器取值（标注在子实体上）。未标注时默认取类名短名。 */
#[Attribute(Attribute::TARGET_CLASS)]
class DiscriminatorValue
{
    public function __construct(public string $value)
    {
    }
}
