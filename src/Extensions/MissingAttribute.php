<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Extensions;

use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;

/**
 * The `MissingValue` a resource drops a key for, joined to the type of the value it stands in for. Kept beside
 * a type that already covers it — `mixed`, any `object` — where the usual union would fold it away: that the
 * key may be left out is a fact of its own, and all that is known where the value is not.
 *
 * @internal
 */
final class MissingAttribute
{
    private const MISSING_VALUE = 'Illuminate\\Http\\Resources\\MissingValue';

    public static function type(): Type
    {
        return new ObjectType(self::MISSING_VALUE);
    }

    public static function besides(Type $type): Type
    {
        return self::joined([$type, self::type()]);
    }

    /** Whether the type is one a missing attribute may be, by name: `mixed` may be anything and says nothing. */
    public static function mayBe(Type $type): bool
    {
        return in_array(self::MISSING_VALUE, array_merge(...array_map(static fn (Type $member): array => $member->getObjectClassNames(), self::members($type))), true);
    }

    /** @param  array<Type>  $types */
    public static function joined(array $types): Type
    {
        $values = [];
        $missing = false;
        foreach ($types as $type) {
            foreach (self::members($type) as $member) {
                if ($member->getObjectClassNames() === [self::MISSING_VALUE]) {
                    $missing = true;
                } else {
                    $values[] = $member;
                }
            }
        }

        $value = $values === [] ? null : TypeCombinator::union(...$values);
        if (! $missing || $value === null || $value instanceof NeverType) {
            return $missing ? self::type() : ($value ?? new MixedType);
        }

        return $value->isSuperTypeOf(self::type())->yes()
            ? new UnionType([...self::members($value), self::type()])
            : TypeCombinator::union($value, self::type());
    }

    /** @return list<Type> */
    private static function members(Type $type): array
    {
        return $type instanceof UnionType ? $type->getTypes() : [$type];
    }
}
