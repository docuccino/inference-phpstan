<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\MapT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Inference\PhpStan\Metadata\ClassMetadataFactory;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Items\Part as TraitPart;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Items\PartsChild;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\OwnConstructor;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Part;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\PartsUser;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\DocBlockTypeProbe;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Payload\ProbeCollection;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Payload\ProbeError;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Payload\ProbeOptional;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\RelativeTypeProbe;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\RelativeTypeProbeBase;

/**
 * Where reflection and docblocks meet in `classMetadata()`. A docblock REPLACES a reflected type only where
 * reflection says nothing usable — a bare `array`, `mixed`, no declared type — which is what lets a promoted
 * `array $errors` still document `list<ErrorDetailData>`; over a precise type it may only PARAMETERISE a
 * generic-less class. Real reflection over an autoloaded probe shaped like a spatie/laravel-data DTO, never
 * hand-built doubles.
 */
function probeMetadataType(string $property): DType
{
    foreach ((new ClassMetadataFactory)->forClass(new ClassRef(DocBlockTypeProbe::class))->properties as $meta) {
        if ($meta->name === $property) {
            return $meta->type;
        }
    }

    throw new RuntimeException('no such property: '.$property);
}

it('takes the precise type a docblock states where reflection is vague', function (string $property, DType $expected): void {
    // Every unqualified class name here is resolved through the declaring file's imports, so a wrong
    // resolution would show up as a ClassT under the wrong namespace rather than as a missing type.
    expect(probeMetadataType($property))->toEqual($expected);
})->with([
    // The promoted `array|ProbeOptional` case: reflection can express neither the element type nor the
    // list-ness, and both arms have to survive.
    'a promoted union whose array arm the @param types' => ['errors', UnionT::of([new ListT(new ClassT(ProbeError::class)), new ClassT(ProbeOptional::class)])],
    'a promoted keyed array' => ['counts', new MapT(ScalarT::string(), ScalarT::int())],
    // Promoted properties may be untyped, which reflection reports as no type at all.
    'a promoted property with no native type' => ['late', new ListT(ScalarT::int())],
    // The tag lives on the parent's constructor; this class's own constructor never mentions it.
    'a promoted property inherited from a parent' => ['inherited', new ListT(new ClassT(ProbeError::class))],
    // A plain property states its type in its own @var — the same gap for the same reason.
    'a plain property with a @var' => ['ownVar', new ListT(new ClassT(ProbeError::class))],
    // A promoted property's own @var is read too: it is where a Data class usually writes the generic,
    // beside the prose describing the member.
    'a promoted property with only a @var' => ['ownVarPromoted', new MapT(ScalarT::string(), ScalarT::int())],
    // Both tags speak, and the constructor @param is the more authoritative — its `list<ProbeError>` over
    // the property's `list<int>`.
    'a promoted property documented twice' => ['paramAndVar', new ListT(new ClassT(ProbeError::class))],
]);

it('parameterises a generic-less class type from the docblock that names its arguments', function (string $property, DType $expected): void {
    // Reflection has no syntax for generics, so a bare `ProbeCollection` is precise and still says nothing
    // about its elements. The docblock supplies only those arguments — never the class, never nullability.
    expect(probeMetadataType($property))->toEqual($expected);
})->with([
    'from the constructor @param' => ['collection', new ClassT(ProbeCollection::class, [ScalarT::int(), new ClassT(ProbeError::class)])],
    'from the property\'s own @var' => ['widenedCollection', new ClassT(ProbeCollection::class, [ScalarT::int(), new ClassT(ProbeError::class)])],
    // The declaration's nullability survives: the arguments are grafted onto the class arm and the null
    // arm is left alone.
    'through a nullable declaration' => ['nullableCollection', UnionT::of([
        new ClassT(ProbeCollection::class, [ScalarT::int(), new ClassT(ProbeError::class)]),
        new NullT,
    ])],
]);

it('leaves a precise class type alone when the docblock would do more than parameterise it', function (string $property): void {
    // The one-directional half of the rule. A docblock that names a different class — a subclass included,
    // which is the same mismatch — a different shape, or nothing parseable, adds no arguments, so the
    // reflected type stands. `widenedCollection` covers the fourth case above: its `@var` also writes
    // `|null` over a non-nullable declaration, and only its arguments are taken.
    expect(probeMetadataType($property))->toEqual(new ClassT(ProbeCollection::class));
})->with([
    'a different class' => ['otherCollection'],
    'a different shape entirely' => ['mismatchedCollection'],
    'a tag that does not parse' => ['garbledCollection'],
]);

it('keeps the reflected type when a docblock would not improve it', function (string $property, string $reason): void {
    $type = probeMetadataType($property);

    expect($type)->toBeInstanceOf(UnknownT::class)
        ->and($type->reason)->toBe($reason);
})->with([
    // A bare `array` in a tag says nothing reflection couldn't, so the native reason survives rather than
    // being laundered into a different flavour of unknown.
    'a promoted @param that is itself a bare array' => ['vague', 'no declared type'],
    'a @var that is itself a bare array' => ['vagueVar', 'no declared type'],
    'no tag at all' => ['noTag', 'untyped array'],
]);

it('never lets a docblock overrule a precise native type', function (): void {
    // The probe's constructor says `@param int $title` over a native `string`. Reflection is authoritative
    // when it is specific, so the tag is not even read.
    expect(probeMetadataType('title'))->toEqual(ScalarT::string());
});

it('enumerates the instance properties and nothing else', function (): void {
    $names = array_map(
        static fn (PropertyMetadata $p): string => $p->name,
        (new ClassMetadataFactory)->forClass(new ClassRef(DocBlockTypeProbe::class))->properties,
    );

    // Declared order, inherited included, the static left out — a static is never part of a payload.
    expect($names)->toBe([
        'ownVar', 'vagueVar', 'noTag', 'errors', 'counts', 'late', 'title', 'vague', 'paramAndVar',
        'ownVarPromoted', 'collection', 'nullableCollection', 'widenedCollection', 'otherCollection',
        'mismatchedCollection', 'garbledCollection', 'inherited', 'magic',
    ])
        ->and($names)->not->toContain('registry');
});

it('adds class-level @property tags without displacing a real property', function (): void {
    // The magic-attribute convention still fills in columns that declare no PHP property, and a native
    // property of the same name stays the more precise one.
    expect(probeMetadataType('magic'))->toEqual(ScalarT::int())
        ->and(probeMetadataType('ownVar'))->toEqual(new ListT(new ClassT(ProbeError::class)));
});

it('reads self, static and parent as the class they are written in', function (string $property, DType $expected): void {
    $types = [];
    foreach ((new ClassMetadataFactory)->forClass(new ClassRef(RelativeTypeProbe::class))->properties as $found) {
        $types[$found->name] = $found->type;
    }

    expect($types[$property])->toEqual($expected);
})->with([
    'a native self' => ['native', new ClassT(RelativeTypeProbe::class)],
    'a nullable native self' => ['nullable', UnionT::of([new ClassT(RelativeTypeProbe::class), new NullT])],
    'self in a docblock' => ['selves', new ListT(new ClassT(RelativeTypeProbe::class))],
    'static in a docblock' => ['statics', new MapT(ScalarT::string(), new ClassT(RelativeTypeProbe::class))],
    'parent in a docblock' => ['parents', new ListT(new ClassT(RelativeTypeProbeBase::class))],
    'self on a class-level tag' => ['magic', new ClassT(RelativeTypeProbe::class)],
    // Inherited, the word still means the class that wrote it.
    'an inherited native self' => ['inherited', UnionT::of([new ClassT(RelativeTypeProbeBase::class), new NullT])],
    'self in an inherited docblock' => ['inheritedSelves', new ListT(new ClassT(RelativeTypeProbeBase::class))],
    // Through a trait, it means the class using the trait.
    'a native self from a trait' => ['borrowed', UnionT::of([new ClassT(RelativeTypeProbe::class), new NullT])],
    'self in a docblock from a trait' => ['borrowedSelves', new ListT(new ClassT(RelativeTypeProbe::class))],
]);

it('reads a docblock against the imports of the file it is written in, a trait\'s included', function (string $class, string $property, string $named): void {
    $types = [];
    foreach ((new ClassMetadataFactory)->forClass(new ClassRef($class))->properties as $found) {
        $types[$found->name] = $found->type;
    }

    expect($types[$property])->toEqual(new ListT(new ClassT($named)));
})->with([
    'a trait' => [PartsUser::class, 'parts', TraitPart::class],
    'a trait of a trait' => [PartsUser::class, 'inner', TraitPart::class],
    'a trait\'s promoted parameter' => [PartsUser::class, 'promoted', TraitPart::class],
    // The constructor that ran is the class's, so its tag is too, though the trait promotes the same name.
    'the class\'s own constructor over a trait\'s' => [OwnConstructor::class, 'promoted', Part::class],
    'a trait of the parent class' => [PartsChild::class, 'parts', TraitPart::class],
    'the class itself' => [PartsUser::class, 'own', Part::class],
    // The parent's own docblock, though the child sits beside the other class of that name.
    'the parent class itself' => [PartsChild::class, 'own', Part::class],
]);

it('memoises per class and stays total for a class that cannot be resolved', function (): void {
    $factory = new ClassMetadataFactory;
    $missing = $factory->forClass(new ClassRef('Docuccino\\Nope\\NotAClass'));

    expect($missing->properties)->toBe([])
        ->and($missing->summary)->toBeNull()
        ->and($missing->dependencyFiles)->toBe([])
        ->and($factory->forClass(new ClassRef('Docuccino\\Nope\\NotAClass')))->toBe($missing)
        ->and($factory->forClass(new ClassRef(DocBlockTypeProbe::class)))
        ->toBe($factory->forClass(new ClassRef(DocBlockTypeProbe::class)));
});
