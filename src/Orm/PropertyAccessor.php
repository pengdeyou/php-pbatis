<?php

declare(strict_types=1);

namespace Pbatis\Orm;

/**
 * 属性访问辅助（父类 private 属性兼容）。
 *
 * PHP 的 `new \ReflectionProperty($class, $name)` **找不到父类的 private 属性**
 * （子类的作用域里看不见父类私有属性），会抛
 * "Property X::$y does not exist"。
 *
 * 这里沿类继承链逐层定位属性的**声明类**，拿到可访问的 ReflectionProperty。
 */
final class PropertyAccessor
{
    private function __construct()
    {
    }

    /**
     * 定位属性（沿继承链找声明类，支持父类 private 属性）。
     *
     * @return \ReflectionProperty|null 找不到时返回 null
     */
    public static function property(object|string $target, string $property): ?\ReflectionProperty
    {
        $class = is_object($target) ? new \ReflectionClass($target) : new \ReflectionClass($target);

        while ($class !== false) {
            foreach ($class->getProperties() as $reflection) {
                if ($reflection->getName() !== $property) {
                    continue;
                }
                if ($reflection->getDeclaringClass()->getName() !== $class->getName()) {
                    // 继承来的属性（public/protected）：交给更上层精确声明
                    break;
                }
                return $reflection;
            }
            $class = $class->getParentClass();
        }

        return null;
    }

    /**
     * 读属性值（父类 private 属性也能读到）。
     */
    public static function getValue(object $entity, string $property): mixed
    {
        $reflection = self::property($entity, $property);
        if ($reflection === null) {
            return null;
        }
        return $reflection->isInitialized($entity) ? $reflection->getValue($entity) : null;
    }

    /**
     * 写属性值（父类 private 属性也能写）。
     */
    public static function setValue(object $entity, string $property, mixed $value): void
    {
        $reflection = self::property($entity, $property);
        if ($reflection === null) {
            throw new \ReflectionException(sprintf('Property %s::$%s does not exist', $entity::class, $property));
        }
        $reflection->setValue($entity, $value);
    }
}
