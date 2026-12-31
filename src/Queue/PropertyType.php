<?php

namespace Paeire\LaravelDeployWatch\Queue;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Traversable;

final class PropertyType
{
    private const SCALARS = ['int', 'float', 'string', 'bool'];

    public static function accepts(ReflectionProperty $property, SerializedValue $value, bool $converts): bool
    {
        $type = $property->getType();

        return $type === null
            || $value->type === 'reference'
            || self::matches($type, $value, $converts, $property->getDeclaringClass());
    }

    private static function matches(ReflectionType $type, SerializedValue $value, bool $converts, ReflectionClass $owner): bool
    {
        if ($value->type === 'null') {
            return $type->allowsNull();
        }

        if ($type instanceof ReflectionUnionType) {
            return collect($type->getTypes())->contains(fn (ReflectionType $option) => self::matches($option, $value, $converts, $owner));
        }

        if ($type instanceof ReflectionIntersectionType) {
            return collect($type->getTypes())->every(fn (ReflectionType $option) => self::matches($option, $value, $converts, $owner));
        }

        if (! $type instanceof ReflectionNamedType) {
            return true;
        }

        return $type->isBuiltin()
            ? self::matchesBuiltin($type->getName(), $value, $converts)
            : self::matchesClass($type->getName(), $value, $owner);
    }

    private static function matchesBuiltin(string $type, SerializedValue $value, bool $converts): bool
    {
        if (in_array($type, ['mixed', $value->type], true)) {
            return true;
        }

        $scalar = in_array($value->type, self::SCALARS, true);

        return match ($type) {
            'float' => $value->type === 'int' || ($converts && $scalar && self::isNumber($value)),
            'int' => $converts && $scalar && self::isNumber($value),
            'string', 'bool' => $converts && $scalar,
            'true' => $value->value === true,
            'false' => $value->value === false,
            'object' => $value->class !== null,
            'iterable' => $value->type === 'array' || ($value->class !== null && is_a($value->class, Traversable::class, true)),
            default => false,
        };
    }

    private static function matchesClass(string $type, SerializedValue $value, ReflectionClass $owner): bool
    {
        if ($value->class === null) {
            return false;
        }

        $expected = match ($type) {
            'self', 'static' => $owner->getName(),
            'parent' => ($owner->getParentClass() ?: $owner)->getName(),
            default => $type,
        };

        return is_a($value->class, $expected, true);
    }

    private static function isNumber(SerializedValue $value): bool
    {
        return $value->type !== 'string' || is_numeric($value->value);
    }
}
