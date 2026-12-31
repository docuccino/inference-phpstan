<?php

declare(strict_types=1);

use Docuccino\Inference\PhpStan\Extensions\ConditionalAttributeReturnTypeExtension;
use Docuccino\Inference\PhpStan\Extensions\MissingAttribute;
use Docuccino\Inference\PhpStan\Support\ProjectFilter;
use Docuccino\Inference\PhpStan\Support\WrappedModelFiles;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources\ProbeAuthor;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources\ProbeAuthorResource;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources\ProbeOwnHelpersResource;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources\ProbePost;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources\ProbePostResource;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources\ProbeTaggedPropertyResource;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources\ProbeTypedPropertyResource;
use Docuccino\Inference\PhpStan\Tests\Support\RealScope;
use Illuminate\Http\Resources\Json\JsonResource;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;

/*
 * What a resource's conditional helpers give, and what a resource around one of them is. Each row states what
 * the framework's own body hands back (`ConditionallyLoadsAttributes`); the extensions run where PHPStan runs
 * them, over its own reflection. What the document makes of the types is the fixture group's.
 */

/** The members of a type, sorted, so a row does not turn on the order an analyser release prints a union in. */
function conditionalMembers(Type $type): string
{
    $members = array_map(static fn (Type $member): string => str_replace(
        ['Illuminate\\Http\\Resources\\MissingValue', 'Illuminate\\Http\\Resources\\', 'Illuminate\\Database\\Eloquent\\', 'Docuccino\\Inference\\PhpStan\\Tests\\Support\\Fixtures\\Resources\\'],
        ['missing', '', '', ''],
        $member->describe(VerbosityLevel::precise()),
    ), $type instanceof UnionType ? $type->getTypes() : [$type]);
    sort($members, SORT_STRING);

    return implode('|', $members);
}

/** The type of an expression in a method of a resource around a post. */
function conditionalType(string $expression, string $resource = 'ProbePostResource', string $method = 'public function row'): string
{
    $code = 'use Docuccino\\Inference\\PhpStan\\Tests\\Support\\Fixtures\\Resources\\{ProbeAuthor, ProbeAuthorResource, ProbeOwnHelpersResource, ProbePost, ProbePostResource}; use Illuminate\\Support\\Collection;'
        .'$resource = new class extends '.$resource.' { '.$method.'(bool $flag, string $any, ?string $maybe, mixed $unknown, array $list, ProbePost $post, ?ProbeAuthor $author) { return '.$expression.'; }'
        .' public function format(string $text): bool { return true; } };';

    return RealScope::returned($code, static fn (Node\Expr $expr, Scope $scope): string => conditionalMembers($scope->getType($expr)))[0];
}

/** @return array<string, list<string>> */
function conditionalParameters(): array
{
    return (new ReflectionClassConstant(ConditionalAttributeReturnTypeExtension::class, 'PARAMETERS'))->getValue();
}

/** @return array<string, array<string, string>> helper → a call of it → what the call gives */
function conditionalRows(): array
{
    return [
        'when' => [
            '$this->when($flag, "a")' => "'a'|missing",
            '$this->when($flag, fn () => 1)' => '1|missing',
            '$this->when($flag, "a", null)' => "'a'|null",
            '$this->when($flag, "a", fn () => 1)' => "'a'|1",
            // `value()` calls a closure alone: any other callable is a value.
            '$this->when($flag, "strlen")' => "'strlen'|missing",
            '$this->when($flag, $unknown)' => 'missing|mixed',
        ],
        'unless' => ['$this->unless($flag, "a")' => "'a'|missing", '$this->unless($flag, "a", "b")' => "'a'|'b'"],
        'merge' => ['$this->merge(["a" => 1])' => 'MergeValue<array{a: 1}>', '$this->merge(fn () => ["a" => 1])' => 'MergeValue<array{a: 1}>'],
        'mergeWhen' => [
            '$this->mergeWhen($flag, ["a" => 1])' => 'MergeValue<array{a: 1}>|missing',
            // Another set of keys, and never a key left out.
            '$this->mergeWhen($flag, ["a" => 1], ["b" => 2])' => 'MergeValue<array{a: 1}>|MergeValue<array{b: 2}>',
        ],
        'mergeUnless' => ['$this->mergeUnless($flag, ["a" => 1])' => 'MergeValue<array{a: 1}>|missing', '$this->mergeUnless($flag, ["a" => 1], ["b" => 2])' => 'MergeValue<array{a: 1}>|MergeValue<array{b: 2}>'],
        'attributes' => ['$this->attributes(["title"])' => 'MergeValue<array<string, mixed>>'],
        'whenHas' => [
            '$this->whenHas("title")' => 'missing|string',
            '$this->whenHas("note")' => 'missing|null|string',
            '$this->whenHas("title", "a")' => "'a'|missing",
            '$this->whenHas("title", fn (string $title) => 1, "b")' => "'b'|1",
            // Two arguments, so the null is handed on and the title is not read.
            '$this->whenHas("title", null)' => 'missing|null',
            '$this->whenHas($any)' => 'missing|mixed',
            '$this->whenHas("nowhere")' => 'missing|mixed',
            '$this->whenHas("not-a-name")' => 'missing|mixed',
            '$this->whenHas(value: "a", attribute: "title")' => "'a'|missing",
        ],
        'whenNull' => ['$this->whenNull($maybe)' => 'missing|null', '$this->whenNull($maybe, "a")' => "'a'|null"],
        'whenNotNull' => [
            '$this->whenNotNull($maybe)' => 'missing|string',
            '$this->whenNotNull($maybe, 1)' => '1|string',
            '$this->whenNotNull($maybe, null)' => 'null|string',
            // The closure is what is not null.
            '$this->whenNotNull(fn (): ?string => $maybe)' => 'missing|null|string',
        ],
        'whenAppended' => [
            '$this->whenAppended("note")' => 'missing|null|string',
            '$this->whenAppended("note", fn () => 1)' => '1|missing',
            '$this->whenAppended("note", null)' => 'missing|null',
            '$this->whenAppended("note", "a", "b")' => "'a'|'b'",
        ],
        'whenLoaded' => [
            '$this->whenLoaded("author")' => 'ProbeAuthor|missing|null',
            '$this->whenLoaded("editors")' => 'Collection<int, ProbeAuthor>|missing',
            // A relation loaded and empty is null, and the closure is not asked.
            '$this->whenLoaded("author", fn (ProbeAuthor $author) => 1)' => '1|missing|null',
            '$this->whenLoaded("author", fn (ProbeAuthor $author) => 1, "none")' => "'none'|1|null",
            '$this->whenLoaded("author", null, "none")' => "'none'|ProbeAuthor|null",
            // A list is never null once it is loaded, known by the model or by what the closure takes.
            '$this->whenLoaded("editors", fn () => 1)' => '1|missing',
            '$this->whenLoaded("nowhere", fn (Collection $list) => 1)' => '1|missing',
            '$this->whenLoaded("nowhere", fn () => 1)' => '1|missing|null',
            // Any model at all: the class they share says nothing of the one sent.
            '$this->whenLoaded("subject")' => 'missing|stdClass',
        ],
        'whenCounted' => [
            '$this->whenCounted("editors")' => 'int|missing',
            '$this->whenCounted("editors", null, 0)' => 'int',
            '$this->whenCounted("editors", fn (int $count) => "many")' => "'many'|missing",
        ],
        'whenAggregated' => [
            '$this->whenAggregated("editors", "id", "count")' => 'int|missing',
            '$this->whenAggregated("editors", "id", "exists")' => 'bool|missing',
            // What a database answers a sum with is its own.
            '$this->whenAggregated("editors", "id", "sum")' => 'missing|mixed',
            '$this->whenAggregated("editors", "id", $any)' => 'missing|mixed',
            '$this->whenAggregated("editors", "id", "count", fn (int $count) => "many")' => "'many'|missing",
            // The largest of none is null, and the closure is not asked.
            '$this->whenAggregated("editors", "id", "max", fn ($largest) => "many")' => "'many'|missing|null",
            '$this->whenAggregated("editors", "id", "count", default: "none")' => "'none'|int",
        ],
        'whenExistsLoaded' => [
            '$this->whenExistsLoaded("editors")' => 'bool|missing',
            '$this->whenExistsLoaded("editors", "yes", "no")' => "'no'|'yes'",
            '$this->whenExistsLoaded("editors", null)' => 'missing|null',
        ],
        'whenPivotLoaded' => ['$this->whenPivotLoaded("post_user", fn () => 1)' => '1|missing', '$this->whenPivotLoaded("post_user", "a", "b")' => "'a'|'b'"],
        'whenPivotLoadedAs' => ['$this->whenPivotLoadedAs("seat", "post_user", fn () => 1)' => '1|missing', '$this->whenPivotLoadedAs("seat", "post_user", "a", "b")' => "'a'|'b'"],
        'transform' => [
            '$this->transform($maybe, fn (string $text) => 1)' => '1|missing',
            '$this->transform($maybe, [$this, "format"], "none")' => "'none'|bool",
            '$this->transform($maybe, "ctype_digit", "none")' => "'none'|bool",
            // Alone in calling a default that can be called.
            '$this->transform($maybe, "ctype_digit", "gc_collect_cycles")' => 'bool|int',
            '$this->transform($maybe, "ctype_digit", $unknown)' => 'mixed',
            '$this->transform($maybe, $unknown)' => 'missing|mixed',
            '$this->transform($maybe, function (string $text): void {})' => 'missing|null',
        ],
    ];
}

it('types each helper as the framework\'s own body hands it back', function (string $call, string $gives): void {
    expect(conditionalType($call))->toBe($gives);
})->with(static function (): Generator {
    foreach (conditionalRows() as $rows) {
        foreach ($rows as $call => $gives) {
            yield $call => [$call, $gives];
        }
    }
});

it('has a row for every helper it types, and types every helper the framework has', function (): void {
    expect(array_keys(conditionalRows()))->toBe(array_keys(conditionalParameters()));

    $conditional = [];
    foreach ((new ReflectionClass(JsonResource::class))->getMethods() as $method) {
        if (preg_match('/@return\s+.*\\\\(MissingValue|MergeValue)\b/', (string) $method->getDocComment()) === 1) {
            $conditional[] = $method->getName();
        }
    }

    expect(count($conditional))->toBeGreaterThan(10)
        ->and(array_values(array_diff($conditional, array_keys(conditionalParameters()))))->toBe([]);
});

it('names the parameters as the installed framework does', function (string $helper, array $parameters): void {
    expect(array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionMethod(JsonResource::class, $helper))->getParameters()))->toBe($parameters);
})->with(static fn () => array_map(static fn (string $helper, array $parameters): array => [$helper, $parameters], array_keys(conditionalParameters()), conditionalParameters()));

it('claims nothing of an argument nobody can see', function (string $call, string $gives): void {
    expect(conditionalType($call))->toBe($gives);
})->with([
    // The spread may hold a default, so not even that the key may be left out.
    'every argument spread in' => ['$this->when(...$list)', 'mixed'],
    'the value spread in' => ['$this->when($flag, ...$list)', 'mixed'],
]);

it('reads a call through parent or self as one on the resource itself', function (string $call, string $gives): void {
    expect(conditionalType($call))->toBe($gives);
})->with([
    'parent' => ['parent::whenLoaded("author")', 'ProbeAuthor|missing|null'],
    'self' => ['self::when($flag, "a")', "'a'|missing"],
]);

it('takes a helper the resource wrote over at its word, and where it gives none as anything', function (string $call, string $gives): void {
    expect(conditionalType($call, 'ProbeOwnHelpersResource'))->toBe($gives);
})->with([
    'one that says' => ['$this->whenCounted("editors")', 'int'],
    'one that does not' => ['$this->whenLoaded("author")', 'missing|mixed'],
    'one that merges' => ['$this->mergeWhen($flag, ["a" => 1])', 'MergeValue|missing'],
    'one it left alone' => ['$this->whenHas("title")', 'missing|string'],
]);

it('types a resource around a value that may be missing or null as what is sent', function (string $made, string $gives): void {
    expect(conditionalType($made))->toBe($gives);
})->with([
    'a relation that may be neither loaded nor there' => ['new ProbeAuthorResource($this->whenLoaded("author"))', 'ProbeAuthorResource|missing|null'],
    'made through make()' => ['ProbeAuthorResource::make($this->whenLoaded("author"))', 'ProbeAuthorResource|missing|null'],
    'a relation with a default' => ['new ProbeAuthorResource($this->whenLoaded("author", null, null))', 'ProbeAuthorResource|null'],
    'a value that may be null' => ['new ProbeAuthorResource($author)', 'ProbeAuthorResource|null'],
    'null' => ['new ProbeAuthorResource(null)', 'ProbeAuthorResource|null'],
    'a value that is there' => ['new ProbeAuthorResource($post)', 'ProbeAuthorResource'],
    'nothing' => ['new ProbeAuthorResource', 'ProbeAuthorResource'],
    // Anything may be null, and saying so of every untyped value would say it of all of them.
    'a value of any type' => ['new ProbeAuthorResource($unknown)', 'ProbeAuthorResource'],
    'a make() of its own' => ['ProbeOwnHelpersResource::make($this->whenLoaded("author"))', 'ProbeOwnHelpersResource'],
    'a class chosen at run time' => ['new $any($this->whenLoaded("author"))', 'object'],
]);

it('leaves a resource made anywhere but in a resource as the resource', function (string $class, string $method): void {
    expect(conditionalType('new ProbeAuthorResource($author)', $class, $method))->toBe('ProbeAuthorResource');
})->with([
    'in another class' => ['ArrayObject', 'public function row'],
    'in a static method of a resource' => ['ProbePostResource', 'public static function row'],
]);

it('keeps that a key may be missing beside a type that covers it', function (Closure $types, string $joined, bool $mayBe): void {
    // Compared where PHPStan's reflection is there to compare with.
    [$answer] = RealScope::returned('return 1;', static function () use ($types): array {
        $type = MissingAttribute::joined($types());

        return [conditionalMembers($type), MissingAttribute::mayBe($type)];
    });

    expect($answer)->toBe([$joined, $mayBe]);
})->with([
    'nothing' => [static fn () => [], 'mixed', false],
    'a value' => [static fn () => [new StringType], 'string', false],
    'a missing value alone' => [static fn () => [MissingAttribute::type()], 'missing', true],
    'a value and a missing one' => [static fn () => [new StringType, MissingAttribute::type()], 'missing|string', true],
    'anything, and missing' => [static fn () => [MissingAttribute::besides(new MixedType)], 'missing|mixed', true],
    'any object, and missing' => [static fn () => [new ObjectWithoutClassType, MissingAttribute::type()], 'missing|object', true],
    'no value, and missing' => [static fn () => [new NeverType, MissingAttribute::type()], 'missing', true],
    'anything' => [static fn () => [new MixedType, new ObjectType(ProbeAuthor::class)], 'mixed', false],
]);

it('names the files of the models a resource is around, and of those their relations give', function (?string $class, array $models): void {
    [$files] = RealScope::returned('return 1;', static fn (Node\Expr $expr, Scope $scope, ReflectionProvider $reflection): array => (new WrappedModelFiles(
        $reflection,
        new ProjectFilter([dirname(__DIR__).'/Support/Fixtures/Resources'], static fn (string $file): string => $file),
    ))->of($class));

    expect(array_map(basename(...), $files))->toEqualCanonicalizing($models);
})->with([
    'its mixin' => [ProbePostResource::class, ['ProbePost.php', 'ProbeAuthor.php']],
    'a mixin of its parent' => [ProbeOwnHelpersResource::class, ['ProbePost.php', 'ProbeAuthor.php']],
    'a model with no relation' => [ProbeAuthorResource::class, ['ProbeAuthor.php']],
    'the tag of its resource' => [ProbeTaggedPropertyResource::class, ['ProbePost.php', 'ProbeAuthor.php']],
    'the type of its resource' => [ProbeTypedPropertyResource::class, ['ProbeAuthor.php']],
    'the framework\'s own' => [JsonResource::class, []],
    'a class that is no resource' => [ProbePost::class, []],
    'a class the analyser does not know' => ['App\\Nowhere', []],
    'no class' => [null, []],
]);
