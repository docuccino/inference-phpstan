<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Support;

use PHPStan\Type\ArrayType;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectShapeType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;

/**
 * The data a JSON response is handed, as the options handed with it encode it: under `JSON_FORCE_OBJECT` every
 * array in it is an object, an empty one or a list included. What an object of a class holds stands as typed.
 *
 * @internal
 */
final class EncodedData
{
    public static function of(Type $data, ?Type $options): Type
    {
        $flags = $options === null ? [] : (ScalarFold::ints($options) ?? []);
        $forcing = array_filter($flags, static fn (int $flag): bool => ($flag & JSON_FORCE_OBJECT) !== 0);
        if ($forcing === []) {
            return $data;
        }

        // Options that force objects on some runs only leave an array either, which no one array type says.
        $forced = self::forced($data);

        return count($forcing) === count($flags) || $forced->equals($data) ? $forced : new MixedType;
    }

    private static function forced(Type $data): Type
    {
        return TypeTraverser::map($data, static function (Type $type, callable $traverse): Type {
            $constant = $type->getConstantArrays();
            // Keyed by strings, it is an object already.
            if (! $type->isArray()->yes() || count($constant) > 1 || ($constant !== [] && $constant[0]->isList()->no())) {
                return $traverse($type);
            }
            if ($constant === []) {
                return new ArrayType(new StringType, self::forced($type->getIterableValueType()));
            }

            $keys = array_map(static fn (Type $key): int|string => $key->getValue(), $constant[0]->getKeyTypes());

            return new ObjectShapeType(
                array_combine($keys, array_map(self::forced(...), $constant[0]->getValueTypes())),
                array_values(array_map(static fn (int $index): int|string => $keys[$index], $constant[0]->getOptionalKeys())),
            );
        });
    }
}
