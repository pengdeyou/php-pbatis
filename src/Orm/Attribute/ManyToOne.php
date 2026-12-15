<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 多对一（外键在本表）。
 *
 * <pre>{@code
 * #[ManyToOne(Address::class, foreignKey: 'address_id', cascade: true)]
 * public ?Address $address = null;
 * }</pre>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class ManyToOne
{
    public function __construct(
        /** 目标实体类。 */
        public string $target,
        /** 本表外键列名；不填则按目标表名推导。 */
        public ?string $foreignKey = null,
        /** 反向属性名（双向关系）。 */
        public ?string $backPopulates = null,
        /** 级联保存（写入时一并持久化目标对象）。 */
        public bool $cascade = false,
        /** 级联删除。 */
        public bool $cascadeDelete = false,
    ) {
    }
}
