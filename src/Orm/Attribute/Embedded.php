<?php

declare(strict_types=1);

namespace Pbatis\Orm\Attribute;

use Attribute;

/**
 * 嵌入对象（对应 Go 的非具名嵌入结构体 / Java 的父类字段继承摊平）。
 *
 * 标注该属性的字段本身**不是一列**：它的内部列字段被递归摊平到宿主实体所在的同一张表。
 * 列名默认按内部属性名的下划线形式生成，可用 {@code prefix} 加统一前缀避免冲突。
 *
 * <pre>{@code
 * class BaseInfo {
 *     #[Column('tenant_id')]
 *     public ?int $tenantId = null;
 * }
 *
 * #[Entity]
 * class Order extends Model {
 *     #[Id]
 *     #[Column('id', autoincrement: true)]
 *     public ?int $id = null;
 *
 *     #[Embedded]                 // BaseInfo::$tenantId → 列 tenant_id
 *     public BaseInfo $base;
 * }
 * }</pre>
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class Embedded
{
    public function __construct(
        /** 列名前缀（如 "b_" 则 tenant_id → b_tenant_id）；不填则无前缀。 */
        public string $prefix = '',
    ) {
    }
}
