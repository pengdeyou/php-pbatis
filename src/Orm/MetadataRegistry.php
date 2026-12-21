<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Orm\Attribute\Column;
use Pbatis\Orm\Attribute\CreatedAt;
use Pbatis\Orm\Attribute\DiscriminatorColumn;
use Pbatis\Orm\Attribute\DiscriminatorValue;
use Pbatis\Orm\Attribute\Embedded;
use Pbatis\Orm\Attribute\Entity;
use Pbatis\Orm\Attribute\Id;
use Pbatis\Orm\Attribute\Inheritance;
use Pbatis\Orm\Attribute\ManyToMany;
use Pbatis\Orm\Attribute\ManyToOne;
use Pbatis\Orm\Attribute\OneToMany;
use Pbatis\Orm\Attribute\SoftDelete;
use Pbatis\Orm\Attribute\Table;
use Pbatis\Orm\Attribute\TenantId;
use Pbatis\Orm\Attribute\UpdatedAt;
use Pbatis\Orm\Attribute\Version;
use Pbatis\Orm\Exception\PbatisException;
use Pbatis\Types\BooleanType;
use Pbatis\Types\DateTimeType;
use Pbatis\Types\FloatType;
use Pbatis\Types\IntegerType;
use Pbatis\Types\JsonType;
use Pbatis\Types\StringType;
use Pbatis\Types\Type;

/**
 * 实体元数据注册表：解析属性并缓存。
 *
 * <p>对应 PyBatis 的 {@code declarative_base()} + registry。</p>
 */
class MetadataRegistry
{
    /** @var array<class-string, EntityMetadata> */
    private array $entities = [];

    /** 注册（或返回已解析的）实体元数据。 */
    public function register(string $entityClass): EntityMetadata
    {
        if (isset($this->entities[$entityClass])) {
            return $this->entities[$entityClass];
        }
        if (!class_exists($entityClass)) {
            throw PbatisException::mappingError('实体类不存在：' . $entityClass);
        }
        $reflection = new \ReflectionClass($entityClass);
        if ($reflection->getAttributes(Entity::class) === []) {
            throw PbatisException::mappingError('类 ' . $entityClass . ' 缺少 #[Entity] 标注');
        }
        $tableAttribute = $reflection->getAttributes(Table::class)[0] ?? null;
        $tableName = $tableAttribute !== null
            ? $tableAttribute->newInstance()->name
            : $this->snakeCase($reflection->getShortName());

        // ---- 继承解析：找到最顶层的实体祖先 ----
        $rootClass = null;
        $cursor = $reflection;
        while (($parent = $cursor->getParentClass()) !== false) {
            if ($parent->getAttributes(Entity::class) !== []) {
                $rootClass = $parent->getName();
            }
            $cursor = $parent;
        }
        $isInheritedEntity = $rootClass !== null;
        $rootReflection = $isInheritedEntity ? new \ReflectionClass($rootClass) : $reflection;

        $sourceAttribute = $rootReflection->getAttributes(Inheritance::class)[0]
            ?? $reflection->getAttributes(Inheritance::class)[0]
            ?? null;
        $inheritanceStrategy = $sourceAttribute !== null
            ? strtoupper($sourceAttribute->newInstance()->strategy)
            : null;
        if ($inheritanceStrategy !== null
            && !in_array($inheritanceStrategy, ['JOINED', 'SINGLE_TABLE'], true)) {
            throw PbatisException::mappingError('不支持的继承策略：' . $inheritanceStrategy);
        }

        $rootTableName = $isInheritedEntity
            ? (($rootTableAttr = $rootReflection->getAttributes(Table::class)[0] ?? null) !== null
                ? $rootTableAttr->newInstance()->name
                : $this->snakeCase($rootReflection->getShortName()))
            : $tableName;

        if ($inheritanceStrategy === 'SINGLE_TABLE' && $isInheritedEntity) {
            $tableName = $rootTableName; // 子类共用根表
        }

        $discriminatorColumn = null;
        $discColAttribute = $rootReflection->getAttributes(DiscriminatorColumn::class)[0] ?? null;
        if ($discColAttribute !== null) {
            $disc = $discColAttribute->newInstance();
            $discriminatorColumn = new ColumnMetadata(
                '__discriminator',
                $disc->name,
                new StringType($disc->length),
                false, false, false, false, null, null
            );
        }

        $discriminatorValue = null;
        if ($inheritanceStrategy !== null) {
            $discValAttribute = $reflection->getAttributes(DiscriminatorValue::class)[0] ?? null;
            $discriminatorValue = $discValAttribute !== null
                ? $discValAttribute->newInstance()->value
                : ($isInheritedEntity ? $reflection->getShortName() : null);
        }

        $propertyTables = [];

        $columns = [];
        $relationships = [];
        $primaryKeys = [];
        $versionColumn = null;
        $versionInitial = 1;
        $softDeleteColumn = null;
        $softDeleteValue = null;
        $activeValue = null;
        $createdAtColumn = null;
        $updatedAtColumn = null;
        $tenantColumn = null;

        // 已占用的物理列名 → 首次出现的属性路径（用于嵌入摊平的列名冲突检测）
        $usedColumnNames = [];

        foreach ($this->flattenProperties($reflection) as $entry) {
            /** @var \ReflectionProperty $property */
            $property = $entry['property'];
            /** @var string $name 属性访问路径（嵌入字段为点路径，如 base.tenantId） */
            $name = $entry['path'];
            /** @var string $prefix 嵌入列名前缀 */
            $prefix = $entry['prefix'];
            if ($property->isStatic()) {
                continue;
            }
            $columnAttribute = $property->getAttributes(Column::class)[0] ?? null;
            $idAttribute = $property->getAttributes(Id::class)[0] ?? null;
            $manyToOne = $property->getAttributes(ManyToOne::class)[0] ?? null;
            $oneToMany = $property->getAttributes(OneToMany::class)[0] ?? null;
            $manyToMany = $property->getAttributes(ManyToMany::class)[0] ?? null;
            $versionAttribute = $property->getAttributes(Version::class)[0] ?? null;
            $softDeleteAttribute = $property->getAttributes(SoftDelete::class)[0] ?? null;
            $createdAtAttribute = $property->getAttributes(CreatedAt::class)[0] ?? null;
            $updatedAtAttribute = $property->getAttributes(UpdatedAt::class)[0] ?? null;
            $tenantAttribute = $property->getAttributes(TenantId::class)[0] ?? null;

            if ($manyToOne !== null) {
                $instance = $manyToOne->newInstance();
                $relationships[$name] = new RelationshipMetadata(
                    $name,
                    RelationshipMetadata::MANY_TO_ONE,
                    $instance->target,
                    $instance->foreignKey,
                    null,
                    $instance->backPopulates,
                    $instance->cascade,
                    $instance->cascadeDelete,
                );
                continue;
            }
            if ($oneToMany !== null) {
                $instance = $oneToMany->newInstance();
                $relationships[$name] = new RelationshipMetadata(
                    $name,
                    RelationshipMetadata::ONE_TO_MANY,
                    $instance->target,
                    null,
                    $instance->mappedBy,
                    null,
                    $instance->cascade,
                    $instance->cascadeDelete,
                    null,
                    null,
                    null,
                    $instance->orderBy,
                );
                continue;
            }
            if ($manyToMany !== null) {
                $instance = $manyToMany->newInstance();
                $relationships[$name] = new RelationshipMetadata(
                    $name,
                    RelationshipMetadata::MANY_TO_MANY,
                    $instance->target,
                    null,
                    null,
                    null,
                    $instance->cascade,
                    false,
                    $instance->joinTable,
                    $instance->joinColumns,
                    $instance->inverseJoinColumns,
                    null,
                );
                continue;
            }
            if ($columnAttribute === null && $idAttribute === null
                && $versionAttribute === null && $softDeleteAttribute === null
                && $createdAtAttribute === null && $updatedAtAttribute === null
                && $tenantAttribute === null
            ) {
                continue;
            }

            $instance = $columnAttribute !== null ? $columnAttribute->newInstance() : new Column();
            $isPrimaryKey = $idAttribute !== null || $instance->autoincrement;
            // 点路径（嵌入字段）取末段做列名推导；显式列名优先，再叠嵌入前缀
            $leafName = strrpos($name, '.') !== false ? substr($name, strrpos($name, '.') + 1) : $name;
            $columnName = $prefix . ($instance->name ?? $this->snakeCase($leafName));
            if (isset($usedColumnNames[$columnName]) && $usedColumnNames[$columnName] !== $name) {
                throw PbatisException::mappingError(sprintf(
                    '列名冲突：%s 与 %s 都映射到列 %s',
                    $usedColumnNames[$columnName],
                    $name,
                    $columnName
                ));
            }
            $usedColumnNames[$columnName] = $name;
            $isAudit = $createdAtAttribute !== null || $updatedAtAttribute !== null;
            $type = $this->resolve_type($instance, $property, $isAudit, $versionAttribute !== null);
            $columns[$name] = new ColumnMetadata(
                $name,
                $columnName,
                $type,
                $instance->nullable,
                $isPrimaryKey,
                $instance->autoincrement,
                $instance->unique,
                $instance->default,
                $instance->foreignKey,
            );
            if ($inheritanceStrategy === 'JOINED') {
                // 嵌入字段（点路径）随宿主实体归属；普通字段按声明类归属
                if (strpos($name, '.') !== false) {
                    $propertyTables[$name] = $rootTableName;
                } else {
                    $declaringClass = (new \ReflectionProperty($entityClass, $name))
                        ->getDeclaringClass()->getName();
                    $propertyTables[$name] = $declaringClass === $entityClass
                        ? $tableName
                        : $rootTableName;
                }
            } elseif ($inheritanceStrategy === 'SINGLE_TABLE') {
                $propertyTables[$name] = $rootTableName;
            }
            if ($isPrimaryKey) {
                $primaryKeys[] = $name;
            }
            if ($versionAttribute !== null) {
                $versionColumn = $columns[$name];
                $versionInitial = $versionAttribute->newInstance()->initial;
            }
            if ($softDeleteAttribute !== null) {
                $softDeleteColumn = $columns[$name];
                $softDeleteValue = $softDeleteAttribute->newInstance()->deletedValue;
                $activeValue = $softDeleteAttribute->newInstance()->activeValue;
            }
            if ($createdAtAttribute !== null) {
                $createdAtColumn = $columns[$name];
            }
            if ($updatedAtAttribute !== null) {
                $updatedAtColumn = $columns[$name];
            }
            if ($tenantAttribute !== null) {
                $tenantColumn = $columns[$name];
            }
        }

        if ($primaryKeys === []) {
            throw PbatisException::mappingError('实体 ' . $entityClass . ' 没有主键（缺少 #[Id]）');
        }

        $metadata = new EntityMetadata(
            $entityClass,
            $tableName,
            $columns,
            $relationships,
            $primaryKeys,
            $versionColumn,
            $versionInitial,
            $softDeleteColumn,
            $softDeleteValue,
            $activeValue,
            $createdAtColumn,
            $updatedAtColumn,
            $tenantColumn,
            $inheritanceStrategy,
            $discriminatorColumn,
            $discriminatorValue,
            $rootClass,
            $rootTableName,
            $propertyTables,
        );
        $this->entities[$entityClass] = $metadata;
        return $metadata;
    }

    /** 取实体元数据（未注册则先注册）。 */
    /** @deprecated 用 {@see metadataFor()} 代替。 */
    public function metadata_for(mixed ...$args): EntityMetadata
    {
        return $this->metadataFor(...$args);
    }

    public function metadataFor(string $entityClass): EntityMetadata
    {
        return $this->register($entityClass);
    }

    /** @return EntityMetadata[] */
    /**
     * 按鉴别器值查找继承子类。
     *
     * @return class-string|null
     */
    /** @deprecated 用 {@see discriminatorClass()} 代替。 */
    public function discriminator_class(mixed ...$args): ?string
    {
        return $this->discriminatorClass(...$args);
    }

    public function discriminatorClass(string $rootClass, string $value): ?string
    {
        foreach ($this->entities() as $entity) {
            if ($entity->rootEntityClass === $rootClass
                && $entity->discriminatorValue === $value) {
                return $entity->entityClass;
            }
        }
        return null;
    }

    public function entities(): array
    {
        return array_values($this->entities);
    }

    /**
     * 扫描已声明的实体类并注册（对应 PyBatis 的 declarative_base 自动收集）。
     *
     * @return EntityMetadata[]
     */
    public function discover(): array
    {
        foreach (get_declared_classes() as $class) {
            if ($class === Model::class || !is_subclass_of($class, Model::class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);
            if ($reflection->isAbstract() || $reflection->getAttributes(Entity::class) === []) {
                continue;
            }
            try {
                $this->register($class);
            } catch (PbatisException) {
                // 跳过不合法的实体（如缺少 #[Id] 主键），避免影响其它实体的发现
                continue;
            }
        }
        return $this->entities();
    }

    /** 推断列类型。 */
    /**
     * 展开属性列表：普通属性原样；#[Embedded] 属性递归摊平其内部字段。
     *
     * 返回条目含：
     *   - property  ReflectionProperty（列属性本身，承载 #[Column]/#[Id] 等注解）
     *   - path      属性访问路径（嵌入字段为点路径，如 base.tenantId）
     *   - prefix    嵌入列名前缀（逐层累加）
     *
     * @param class-string[] $stack 正在展开的嵌入类栈（循环检测）
     * @return array<int, array{property: \ReflectionProperty, path: string, prefix: string}>
     */
    private function flattenProperties(
        \ReflectionClass $reflection,
        string $basePath = '',
        string $basePrefix = '',
        array $stack = [],
    ): array {
        $stack[] = $reflection->getName();
        $out = [];
        foreach ($this->collectProperties($reflection) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $embedded = $property->getAttributes(Embedded::class)[0] ?? null;
            if ($embedded === null) {
                $path = $basePath === '' ? $property->getName() : $basePath . '.' . $property->getName();
                $out[] = ['property' => $property, 'path' => $path, 'prefix' => $basePrefix];
                continue;
            }

            $type = $property->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                throw PbatisException::mappingError(
                    '#[Embedded] 属性 ' . $property->getName() . ' 必须声明为对象类类型'
                );
            }
            $embeddedClass = $type->getName();
            if (in_array($embeddedClass, $stack, true)) {
                throw PbatisException::mappingError(
                    '#[Embedded] 循环引用：' . implode(' → ', $stack) . ' → ' . $embeddedClass
                );
            }
            if (!class_exists($embeddedClass)) {
                throw PbatisException::mappingError('嵌入类不存在：' . $embeddedClass);
            }
            $instance = $embedded->newInstance();
            $path = $basePath === '' ? $property->getName() : $basePath . '.' . $property->getName();
            $prefix = $basePrefix . $instance->prefix;
            $out = array_merge($out, $this->flattenProperties(
                new \ReflectionClass($embeddedClass),
                $path,
                $prefix,
                $stack
            ));
        }
        return $out;
    }

    /**
     * 收集实体的全部属性（含**父类 private 属性**）。
     *
     * PHP 的 ReflectionClass::getProperties() 只返回「当前类 + 继承来的 public/protected」，
     * **父类的 private 属性不会返回**，导致继承场景下父类字段被静默丢弃
     * （与 Java 的 ReflectionKit.getFieldList 语义不一致）。
     *
     * 这里沿父类链补齐 private 属性；同名属性以「子类优先」为准。
     *
     * @return array<int, \ReflectionProperty>
     */
    private function collectProperties(\ReflectionClass $reflection): array
    {
        $properties = [];
        foreach ($reflection->getProperties() as $property) {
            $properties[$property->getName()] = $property;
        }

        $parent = $reflection->getParentClass();
        while ($parent !== false) {
            foreach ($parent->getProperties() as $property) {
                $name = $property->getName();
                if (isset($properties[$name])) {
                    // 子类（或更近的父类）已有同名属性 → 跳过
                    continue;
                }
                if (!$property->isPrivate() || $property->isStatic()) {
                    continue;
                }
                $properties[$name] = $property;
            }
            $parent = $parent->getParentClass();
        }

        return array_values($properties);
    }

    private function resolve_type(
        Column $attribute,
        \ReflectionProperty $property,
        bool $isAudit = false,
        bool $isVersion = false,
    ): Type {
        if ($attribute->type !== null) {
            $typeClass = $attribute->type;
            if (!is_subclass_of($typeClass, Type::class)) {
                throw PbatisException::mappingError('类型必须实现 Pbatis\Types\Type：' . $typeClass);
            }
            /** @var Type $type */
            $type = new $typeClass();
            if ($type instanceof StringType && $attribute->length !== null) {
                return new StringType($attribute->length);
            }
            return $type;
        }
        if ($isVersion) {
            // 版本号必须是整数
            return new IntegerType();
        }
        if ($isAudit) {
            // 审计列固定为 DATETIME
            return new DateTimeType();
        }
        $phpType = $property->getType();
        if ($phpType instanceof \ReflectionNamedType) {
            return match ($phpType->getName()) {
                'int' => new IntegerType(),
                'float' => new FloatType(),
                'bool' => new BooleanType(),
                'array' => new JsonType(),
                'string' => new StringType($attribute->length ?? 255),
                default => $phpType->getName() === \DateTimeInterface::class
                    ? new DateTimeType()
                    : new StringType($attribute->length ?? 255),
            };
        }
        return new StringType($attribute->length ?? 255);
    }

    /** 驼峰转下划线。 */
    /** @deprecated 用 {@see snakeCase()} 代替。 */
    public function snake_case(mixed ...$args): string
    {
        return $this->snakeCase(...$args);
    }

    public function snakeCase(string $name): string
    {
        $converted = preg_replace('/(?<!^)[A-Z]/', '_$0', $name) ?? $name;
        return strtolower($converted);
    }
}
