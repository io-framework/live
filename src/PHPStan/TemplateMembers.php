<?php

namespace Io\Live\PHPStan;

use PHPStan\Reflection\{ClassReflection, MethodReflection, PropertyReflection};
use PHPStan\Rules\Methods\AlwaysUsedMethodExtension;
use PHPStan\Rules\Properties\ReadWritePropertiesExtension;
use Io\Live\{Component, Connected, Disconnected, Every, Ref};

/**
 * PHPStan does not read templates: to it, a private property that only a component's template shows is never
 * read, and a private method only a template or a timer calls is unused. These count as used in a #[Component]
 * class, and a #[Ref] property as written, since the circuit fills it. Loaded by PHPStan only (extension.neon, included through phpstan/extension-installer).
 */
final class TemplateMembers implements ReadWritePropertiesExtension, AlwaysUsedMethodExtension
{
    public function isAlwaysRead(PropertyReflection $property, string $propertyName): bool
    {
        return self::isComponent($property->getDeclaringClass());
    }

    /** A #[Ref] property: the circuit fills it */
    public function isAlwaysWritten(PropertyReflection $property, string $propertyName): bool
    {
        return self::isReference($property, $propertyName);
    }

    public function isInitialized(PropertyReflection $property, string $propertyName): bool
    {
        return self::isReference($property, $propertyName);
    }

    public function isAlwaysUsed(MethodReflection $method): bool
    {
        return self::isComponent($method->getDeclaringClass())
            || $method->getDeclaringClass()->getNativeReflection()->getMethod($method->getName())->getAttributes(Every::class) !== []
            || $method->getDeclaringClass()->getNativeReflection()->getMethod($method->getName())->getAttributes(Connected::class) !== []
            || $method->getDeclaringClass()->getNativeReflection()->getMethod($method->getName())->getAttributes(Disconnected::class) !== [];
    }

    private static function isReference(PropertyReflection $property, string $propertyName): bool
    {
        $native = $property->getDeclaringClass()->getNativeReflection();

        return self::isComponent($property->getDeclaringClass())
            && $native->hasProperty($propertyName)
            && $native->getProperty($propertyName)->getAttributes(Ref::class) !== [];
    }

    private static function isComponent(ClassReflection $class): bool
    {
        return $class->getNativeReflection()->getAttributes(Component::class) !== [];
    }
}
