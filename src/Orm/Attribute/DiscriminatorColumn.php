<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/** 鉴别器列定义（标注在继承根实体上）。 */
#[Attribute(Attribute::TARGET_CLASS)]
class DiscriminatorColumn
{
    public function __construct(
        public string $name = 'dtype',
        public int $length = 31,
    ) {
    }
}
