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

    /**
     * 按点路径读值（如 base.tenantId）。
     *
     * 沿路径逐段定位；任一段为 null / 未初始化 → 返回 null（不抛错）。
     * 单段路径等价于 {@see getValue()}。
     */
    public static function getPath(object $entity, string $path): mixed
    {
        if (strpos($path, '.') === false) {
            return self::getValue($entity, $path);
        }
        $current = $entity;
        foreach (explode('.', $path) as $segment) {
            if (!is_object($current)) {
                return null;
            }
            $reflection = self::property($current, $segment);
            if ($reflection === null || !$reflection->isInitialized($current)) {
                return null;
            }
            $current = $reflection->getValue($current);
        }
        return $current;
    }

    /**
     * 按点路径写值（如 base.tenantId）。
     *
     * 中间段为 null / 未初始化时，按声明类型自动实例化（要求有无参构造）。
     * 单段路径等价于 {@see setValue()}。
     */
    public static function setPath(object $entity, string $path, mixed $value): void
    {
        if (strpos($path, '.') === false) {
            self::setValue($entity, $path, $value);
            return;
        }
        $segments = explode('.', $path);
        $current = $entity;
        $last = array_pop($segments);
        foreach ($segments as $segment) {
            $reflection = self::property($current, $segment);
            if ($reflection === null) {
                throw new \ReflectionException(sprintf(
                    'Property %s::$%s does not exist',
                    $current::class,
                    $segment
                ));
            }
            $next = $reflection->isInitialized($current) ? $reflection->getValue($current) : null;
            if ($next === null) {
                $type = $reflection->getType();
                if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                    throw new \ReflectionException(sprintf(
                        '无法自动实例化嵌入属性 %s::$%s（非对象类型）',
                        $current::class,
                        $segment
                    ));
                }
                $class = $type->getName();
                $next = new $class();
                $reflection->setValue($current, $next);
            }
            $current = $next;
        }
        self::setValue($current, $last, $value);
    }
}
