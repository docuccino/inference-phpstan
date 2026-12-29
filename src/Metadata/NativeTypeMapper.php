<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Metadata;

use Docuccino\Core\Extensions\Schema\EnumReflection;
use Docuccino\Core\Inference\DType\CallableT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\DType\IntersectionT;
use Docuccino\Core\Inference\DType\NeverT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\DType\VoidT;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Maps a native PHP `ReflectionType` to a {@see DType} for {@see ClassMetadataFactory}. Stays literal: a
 * bare `array` is `UnknownT`, and refining that from a docblock is the factory's job, not this table's.
 *
 * @internal
 */
final class NativeTypeMapper
{
    /** @param  ReflectionClass<object>|null  $class  whose member the type is; a trait's counts as its user's */
    public function map(?ReflectionType $type, ?ReflectionClass $class = null): DType
    {
        if ($type === null) {
            return new UnknownT('no declared type');
        }

        if ($type instanceof ReflectionUnionType) {
            return UnionT::of(array_values(array_map(fn (ReflectionType $t): DType => $this->map($t, $class), $type->getTypes())));
        }

        if ($type instanceof ReflectionIntersectionType) {
            return IntersectionT::of(array_values(array_map(fn (ReflectionType $t): DType => $this->map($t, $class), $type->getTypes())));
        }

        if ($type instanceof ReflectionNamedType) {
            $mapped = $this->named(self::resolved($type->getName(), $class));

            if ($type->allowsNull() && $type->getName() !== 'null' && $type->getName() !== 'mixed') {
                return UnionT::of([$mapped, new NullT]);
            }

            return $mapped;
        }

        return new UnknownT('unsupported reflection type');
    }

    /**
     * PHP 8.5 names the class behind `self` and `parent` itself, except in a trait; otherwise the word arrives as written.
     *
     * @param  ReflectionClass<object>|null  $class
     */
    private static function resolved(string $name, ?ReflectionClass $class): string
    {
        return match (strtolower($name)) {
            'self' => $class?->getName(),
            'parent' => ($class?->getParentClass() ?: null)?->getName(),
            default => null,
        } ?? $name;
    }

    private function named(string $name): DType
    {
        return match ($name) {
            'int' => ScalarT::int(),
            'string' => ScalarT::string(),
            'float' => ScalarT::float(),
            'bool', 'true', 'false' => ScalarT::bool(),
            'null' => new NullT,
            'void' => new VoidT,
            'never' => new NeverT,
            'callable', 'Closure' => new CallableT,
            'array' => new UnknownT('untyped array'),
            'iterable' => new UnknownT('iterable'),
            'object' => new UnknownT('object'),
            'mixed' => new UnknownT('mixed'),
            'self', 'static', 'parent' => new UnknownT($name),
            default => enum_exists($name) ? new EnumT($name, EnumReflection::names($name)) : new ClassT($name),
        };
    }
}
