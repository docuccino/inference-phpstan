<?php

declare(strict_types=1);

use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\MapT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Inference\PhpStan\Support\EncodedData;
use Docuccino\Inference\PhpStan\Translation\TypeTranslator;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;

/** `json_encode($data, JSON_FORCE_OBJECT)` writes `{}` for `[]` and `{"0":"a"}` for `["a"]`, at every depth. */
function encodedList(Type $value): Type
{
    return new IntersectionType([new ArrayType(new IntegerType, $value), new AccessoryArrayListType]);
}

/** @param array<int|string, Type> $members */
function encodedShape(array $members, string ...$optional): Type
{
    $builder = ConstantArrayTypeBuilder::createEmpty();
    foreach ($members as $key => $type) {
        $builder->setOffsetValueType(is_int($key) ? new ConstantIntegerType($key) : new ConstantStringType($key), $type, in_array((string) $key, $optional, true));
    }

    return $builder->getArray();
}

it('reads what JSON_FORCE_OBJECT sends each array as', function (Closure $data, DType $expected): void {
    expect((new TypeTranslator)->translate(EncodedData::of($data(), new ConstantIntegerType(JSON_PRETTY_PRINT | JSON_FORCE_OBJECT)))->toArray())->toBe($expected->toArray());
})->with([
    'an empty array' => [fn (): Type => encodedShape([]), new ArrayShapeT([], isObject: true)],
    'a tuple' => [fn (): Type => encodedShape([new StringType, new IntegerType]), new ArrayShapeT([new ArrayShapeField('0', ScalarT::string()), new ArrayShapeField('1', ScalarT::int())], isObject: true)],
    'a tuple whose last item may be missing' => [fn (): Type => encodedShape([new StringType, new IntegerType], '1'), new ArrayShapeT([new ArrayShapeField('0', ScalarT::string()), new ArrayShapeField('1', ScalarT::int(), true)], isObject: true)],
    'a list' => [fn (): Type => encodedList(new StringType), new MapT(ScalarT::string(), ScalarT::string())],
    'a list of lists' => [fn (): Type => encodedList(encodedList(new StringType)), new MapT(ScalarT::string(), new MapT(ScalarT::string(), ScalarT::string()))],
    'an array of unknown keys' => [fn (): Type => new ArrayType(new MixedType, new MixedType), new MapT(ScalarT::string(), new UnknownT('mixed'))],
    'a list in a keyed array' => [fn (): Type => encodedShape(['ids' => encodedList(new IntegerType)]), new ArrayShapeT([new ArrayShapeField('ids', new MapT(ScalarT::string(), ScalarT::int()))])],
    'a list or null' => [fn (): Type => new UnionType([encodedList(new StringType), new NullType]), UnionT::of([new MapT(ScalarT::string(), ScalarT::string()), new NullT])],
    'a scalar' => [fn (): Type => new StringType, ScalarT::string()],
    // What it holds is its class's to say.
    'an object' => [fn (): Type => new ObjectType('App\\Models\\User'), new ClassT('App\\Models\\User')],
]);

it('changes nothing where no option forces an object', function (?Type $options): void {
    expect((new TypeTranslator)->translate(EncodedData::of(encodedList(new StringType), $options)))->toEqual(new ListT(ScalarT::string()));
})->with([
    'none passed' => [null],
    'JSON_PRETTY_PRINT' => [new ConstantIntegerType(JSON_PRETTY_PRINT)],
    'an int nothing folds' => [new IntegerType],
]);

it('claims no array type for options that force objects on some runs only', function (): void {
    $sometimes = new UnionType([new ConstantIntegerType(0), new ConstantIntegerType(JSON_FORCE_OBJECT)]);

    expect((new TypeTranslator)->translate(EncodedData::of(encodedList(new StringType), $sometimes)))->toBeInstanceOf(UnknownT::class)
        // Keyed, it is an object on both.
        ->and((new TypeTranslator)->translate(EncodedData::of(encodedShape(['id' => new ConstantIntegerType(1)]), $sometimes)))->toEqual(new ArrayShapeT([new ArrayShapeField('id', new LiteralT(1))]));
});
