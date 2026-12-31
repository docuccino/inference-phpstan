<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;

/**
 * A returned variable is read where it is returned, whatever was done to it since it was assigned: PHP hands
 * back what it holds then. Only a response is followed back to where it was built.
 */
it('reads a returned variable as what it holds there', function (string $file, string $class, string $method, array $types): void {
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/'.$file, 'App\\'.$class, $method));

    expect(array_map(static fn (ReturnSite $site): array => $site->type->toArray(), $analysis->returns))
        ->toEqual(array_map(static fn (DType $type): array => $type->toArray(), $types));
})->with([
    'an accessor writing by reference' => ['Models/RoutedParcel.php', 'Models\\RoutedParcel', 'getWeightAttribute', [ScalarT::int()]],
    'an accessor filling a list' => ['Models/RoutedParcel.php', 'Models\\RoutedParcel', 'getHubsAttribute', [new ListT(ScalarT::string())]],
    'an accessor that has tested it' => ['Models/RoutedParcel.php', 'Models\\RoutedParcel', 'getCourierAttribute', [new LiteralT('none'), ScalarT::string()]],
    'a caster looping by reference' => ['Casts/RouteStops.php', 'Casts\\RouteStops', 'get', [new ListT(new ArrayShapeT([
        new ArrayShapeField('name', ScalarT::string()),
        new ArrayShapeField('position', ScalarT::int()),
    ]))]],
    'a toArray() that takes a key away' => ['Http/Resources/RoutedParcelResource.php', 'Http\\Resources\\RoutedParcelResource', 'toArray', [new ArrayShapeT([
        new ArrayShapeField('id', new LiteralT(1)),
        new ArrayShapeField('courier', new LiteralT('none')),
    ])]],
])->group('fixture');

it('reads what a match filled in as the matches', function (): void {
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/Models/RoutedParcel.php', 'App\\Models\\RoutedParcel', 'getPostcodeAttribute'));

    // The variable's first value is the null `preg_match()` replaces.
    expect($analysis->returns)->toHaveCount(1)
        ->and(json_encode($analysis->returns[0]->type->toArray()))->toContain('"arrayShape"')->not->toContain('"null"');
})->group('fixture');
