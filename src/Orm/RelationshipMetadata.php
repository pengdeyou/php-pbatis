<?php

declare(strict_types=1);

namespace Pbatis\Orm;

/** 关系元数据。 */
class RelationshipMetadata
{
    public const MANY_TO_ONE = 'MANY_TO_ONE';
    public const ONE_TO_MANY = 'ONE_TO_MANY';
    public const MANY_TO_MANY = 'MANY_TO_MANY';

    public function __construct(
        public readonly string $property,
        public readonly string $kind,
        public readonly string $target,
        public readonly ?string $foreignKey = null,
        public readonly ?string $mappedBy = null,
        public readonly ?string $backPopulates = null,
        public readonly bool $cascade = false,
        public readonly bool $cascadeDelete = false,
        public readonly ?string $joinTable = null,
        public readonly ?string $joinColumns = null,
        public readonly ?string $inverseJoinColumns = null,
        public readonly ?string $orderBy = null,
    ) {
    }

    public function isCollection(): bool
    {
        return $this->kind === self::ONE_TO_MANY || $this->kind === self::MANY_TO_MANY;
    }
}
