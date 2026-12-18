<?php

declare(strict_types=1);

namespace Pbatis\Orm;

use Pbatis\Orm\Exception\PbatisException;

/**
 * 实体基类。
 *
 * <p>对应 PyBatis 的 {@code declarative_base()}：继承本类并标注 {@code #[Entity]} 即可。</p>
 *
 * <pre>{@code
 * #[Entity]
 * #[Table('users')]
 * class User extends Model {
 *     #[Id]
 *     #[Column('id', autoincrement: true)]
 *     public ?int $id = null;
 *
 *     #[Column('name', length: 50)]
 *     public string $name = '';
 * }
 * }</pre>
 */
abstract class Model implements \JsonSerializable
{
    /** 共享的元数据注册表。 */
    protected static ?MetadataRegistry $registry = null;

    /** @var array<string, mixed> 已加载的关系 */
    private array $loadedRelations = [];

    /** 绑定的会话（用于懒加载）。 */
    protected ?Session $__session = null;

    /** 元数据注册表（所有实体共享）。 */
    public static function registry(): MetadataRegistry
    {
        if (static::$registry === null) {
            static::$registry = new MetadataRegistry();
        }
        return static::$registry;
    }

    /** 实体元数据。 */
    public static function metadata(): EntityMetadata
    {
        return static::registry()->metadataFor(static::class);
    }

    /**
     * 懒加载关系属性。
     */
    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->loadedRelations)) {
            return $this->loadedRelations[$name];
        }
        $metadata = static::metadata();
        $relationship = $metadata->getRelationship($name);
        if ($relationship === null) {
            throw PbatisException::mappingError(
                '实体 ' . static::class . ' 没有属性或关系：' . $name);
        }
        if ($this->__session === null) {
            throw PbatisException::invalidTransactionState(
                '会话已关闭，无法加载关系：' . $name);
        }
        $value = $this->__session->loadRelationship($this, $relationship);
        $this->loadedRelations[$name] = $value;
        return $value;
    }

    /** 记录已加载的关系值。 */
    /** @deprecated 用 {@see setLoadedRelation()} 代替。 */
    public function set_loaded_relation(mixed ...$args): void
    {
        $this->setLoadedRelation(...$args);
    }

    public function setLoadedRelation(string $name, mixed $value): void
    {
        $this->loadedRelations[$name] = $value;
    }

    /** 绑定会话。 */
    /** @deprecated 用 {@see bindSession()} 代替。 */
    public function bind_session(mixed ...$args): void
    {
        $this->bindSession(...$args);
    }

    public function bindSession(?Session $session): void
    {
        $this->__session = $session;
    }

    /** 是否已加载关系。 */
    /** @deprecated 用 {@see isRelationshipLoaded()} 代替。 */
    public function is_relationship_loaded(mixed ...$args): bool
    {
        return $this->isRelationshipLoaded(...$args);
    }

    public function isRelationshipLoaded(string $name): bool
    {
        return array_key_exists($name, $this->loadedRelations);
    }

    /** 清空已加载关系（用于 refresh）。 */
    /** @deprecated 用 {@see clearLoadedRelations()} 代替。 */
    public function clear_loaded_relations(mixed ...$args): void
    {
        $this->clearLoadedRelations(...$args);
    }

    public function clearLoadedRelations(): void
    {
        $this->loadedRelations = [];
    }

    /**
     * 实体转数组（只含列字段，键为列名）。
     *
     * <p>让实体可以直接被 JSON 编码（{@see jsonSerialize()}），
     * 例如在 Web 框架里直接把实体作为响应体返回。</p>
     *
     * @param bool $withRelations 是否附带已加载的关系
     */
    public function toArray(bool $withRelations = false): array
    {
        $out = [];

        foreach (static::metadata()->columns as $column) {
            $property = $column->property;
            if (!property_exists($this, $property)) {
                continue;
            }
            $reflection = PropertyAccessor::property($this, $property);
            $out[$column->column] = $reflection !== null && $reflection->isInitialized($this)
                ? $reflection->getValue($this)
                : null;
        }

        if ($withRelations) {
            foreach ($this->loadedRelations as $name => $value) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /** JSON 序列化（{@see toArray()}）。 */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
