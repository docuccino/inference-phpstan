<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Translation;

use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Extensions\Schema\EnumReflection;
use Docuccino\Core\Inference\DType\ArrayKey;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\CallableT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\DType\IntersectionT;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NeverT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\DType\VoidT;
use PHPStan\Type\Accessory\AccessoryType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectShapeType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use stdClass;
use Throwable;

/**
 * Translates a PHPStan `Type` into the closed {@see DType} set (docs/design/inference-embedding.md §5).
 * Translation is eager, so results serialize and cross a process boundary; class *expansion* stays
 * lazy behind `classMetadata()`.
 *
 * Detection goes through PHPStan's BC-stable accessors (`getConstantStrings()`, `isArray()`, …) rather than
 * `instanceof` on the type hierarchy, per PHPStan's own guidance. The handful of remaining `instanceof`s
 * decompose union/intersection/generic/accessory types, which no accessor exposes; each carries its own
 * line-scoped ignore. No booted container is needed, which is why the unit tests can be table-driven.
 *
 * @internal
 */
final class TypeTranslator
{
    public function translate(Type $type, ?TranslationBudget $budget = null): DType
    {
        $budget ??= new TranslationBudget;

        if ($budget->exhausted()) {
            return new UnknownT('translation depth budget exhausted');
        }

        if ($type->isNull()->yes()) {
            return new NullT;
        }
        if ($type->isVoid()->yes()) {
            return new VoidT;
        }
        if ($type instanceof NeverType) {
            return new NeverT;
        }

        // Constant scalars → literals, before the general scalar checks below.
        $literal = $this->constantLiteral($type);
        if ($literal !== null) {
            return $literal;
        }

        // Constant array → shape, before the general array handling below.
        $constantArrays = $type->getConstantArrays();
        if (count($constantArrays) === 1) {
            return $this->translateConstantArray($constantArrays[0], $budget);
        }

        // @phpstan-ignore phpstanApi.instanceofType (only the shape itself exposes its property list)
        if ($type instanceof ObjectShapeType) {
            return $this->translateObjectShape($type, $budget);
        }

        if ($type instanceof UnionType) {
            return UnionT::of(array_map(
                fn (Type $t): DType => $this->translate($t, $budget->descend()),
                $type->getTypes(),
            ));
        }

        // @phpstan-ignore phpstanApi.instanceofType (structural decomposition; no accessor exposes members)
        if ($type instanceof IntersectionType) {
            return $this->translateIntersection($type, $budget);
        }

        if ($type instanceof TemplateType) {
            return $this->translate($type->getBound(), $budget->descend());
        }

        // @phpstan-ignore phpstanApi.instanceofType (only GenericObjectType carries resolved type args)
        if ($type instanceof GenericObjectType) {
            return $this->translateObject($type->getClassName(), array_values($type->getTypes()), $budget);
        }
        $objectClasses = $type->getObjectClassNames();
        if (count($objectClasses) === 1) {
            return $this->translateObject($objectClasses[0], [], $budget);
        }

        if ($type->isArray()->yes()) {
            $value = $this->translate($type->getIterableValueType(), $budget->descend());
            if ($type->isList()->yes()) {
                return new ListT($value);
            }

            // `isList()` is only MAYBE for `array<int, V>`, so the key decides. Same rule, same answer as
            // the docblock path — core's ArrayKey is the one implementation both call.
            return ArrayKey::arrayOf($this->translate($type->getIterableKeyType(), $budget->descend()), $value);
        }

        if ($type->isCallable()->yes()) {
            return new CallableT;
        }

        if ($type->isInteger()->yes()) {
            return ScalarT::int();
        }
        if ($type->isString()->yes()) {
            return ScalarT::string();
        }
        if ($type->isFloat()->yes()) {
            return ScalarT::float();
        }
        if ($type->isBoolean()->yes()) {
            return ScalarT::bool();
        }

        return new UnknownT($this->describe($type));
    }

    private function constantLiteral(Type $type): ?LiteralT
    {
        $strings = $type->getConstantStrings();
        if (count($strings) === 1) {
            return new LiteralT($strings[0]->getValue());
        }

        if ($type->isConstantScalarValue()->yes()) {
            $values = $type->getConstantScalarValues();
            if (count($values) === 1 && is_scalar($values[0])) {
                return new LiteralT($values[0]);
            }
        }

        return null;
    }

    private function translateConstantArray(ConstantArrayType $type, TranslationBudget $budget): DType
    {
        $keyTypes = $type->getKeyTypes();
        $valueTypes = $type->getValueTypes();
        $optionalKeys = $type->getOptionalKeys();

        $fields = [];
        foreach ($keyTypes as $i => $keyType) {
            // Constant-array keys are always ConstantInteger|ConstantString, so getValue() lands in
            // ArrayShapeField's int|string key domain.
            $key = $keyType->getValue();
            $valueType = $valueTypes[$i] ?? null;
            $fields[] = new ArrayShapeField(
                $key,
                $valueType instanceof Type ? $this->translate($valueType, $budget->descend()) : new UnknownT('missing value type'),
                in_array($i, $optionalKeys, true),
            );
        }

        return new ArrayShapeT($fields, $type->isList()->yes());
    }

    /** `object{a: int, b?: string}`, what `(object) [...]` is typed as: its properties are the JSON object's members. */
    private function translateObjectShape(ObjectShapeType $type, TranslationBudget $budget): ArrayShapeT
    {
        $optional = array_map(strval(...), $type->getOptionalProperties());

        $fields = [];
        foreach ($type->getProperties() as $name => $propertyType) {
            $fields[] = new ArrayShapeField(
                (string) $name,
                $this->translate($propertyType, $budget->descend()),
                in_array((string) $name, $optional, true),
            );
        }

        return new ArrayShapeT($fields, isObject: true);
    }

    private function translateIntersection(IntersectionType $type, TranslationBudget $budget): DType
    {
        // A non-constant `list<V>` arrives as `ArrayType(int, V)` intersected with the list accessory, and
        // that accessory is the only thing saying "JSON array". Dropping it below would leave a bare
        // int-keyed ArrayType, which reads as a MapT and emits an object schema — so settle list-ness
        // against the whole intersection before decomposing it.
        if ($type->isList()->yes()) {
            return new ListT($this->translate($type->getIterableValueType(), $budget->descend()));
        }

        // `(object) [...]` is typed `object{…}&stdClass`. stdClass declares no property, so beside a shape it
        // says nothing the shape does not — and kept, it would publish as a second, bare `allOf` member.
        $shaped = array_filter(
            $type->getTypes(),
            // @phpstan-ignore phpstanApi.instanceofType (only the shape itself exposes its property list)
            static fn (Type $member): bool => $member instanceof ObjectShapeType,
        ) !== [];

        // Accessory types (non-empty-string, has-offset, …) refine but aren't documentable shapes, so drop
        // them; a single survivor collapses to itself.
        $survivors = [];
        foreach ($type->getTypes() as $member) {
            // @phpstan-ignore phpstanApi.interface (accessory detection has no BC-stable accessor)
            if ($member instanceof AccessoryType) {
                continue;
            }
            if ($shaped && $member->getObjectClassNames() === [stdClass::class]) {
                continue;
            }
            $survivors[] = $this->translate($member, $budget->descend());
        }

        if ($survivors === []) {
            return new UnknownT($this->describe($type));
        }

        return IntersectionT::of($survivors);
    }

    /**
     * @param  list<Type>  $typeArgs
     */
    private function translateObject(string $className, array $typeArgs, TranslationBudget $budget): DType
    {
        // Asking loads the class, which throws where its package is not installed: that is no enum.
        if (DeclarationFiles::reflect($className)?->isEnum() === true) {
            return new EnumT($className, EnumReflection::names($className));
        }

        return new ClassT(
            $className,
            array_map(fn (Type $t): DType => $this->translate($t, $budget->descend()), $typeArgs),
        );
    }

    private function describe(Type $type): string
    {
        try {
            return $type->describe(VerbosityLevel::typeOnly());
        } catch (Throwable) {
            return 'unresolved type';
        }
    }
}
