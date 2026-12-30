<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;

/**
 * A body made of an array nothing says the keys of (`app/Http/Controllers/UntypedArrayController.php`).
 * `$request->all()` is sent as `{"name":"Ada"}` for one request and `["Ada"]` for the next, so it is published
 * as either, wherever in a body it stands. An array whose type does say is published as it says.
 */
beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
});

it('publishes an array of unknown keys as a list or an object', function (): void {
    $methods = ['helper', 'json', 'constructed', 'returned', 'nested', 'extended', 'nullable', 'values', 'anyKey', 'nullableValues', 'numbered', 'named', 'settings'];
    $published = [];
    foreach (FixtureRunner::analyzeMany('app/Http/Controllers/UntypedArrayController.php', 'App\\Http\\Controllers\\UntypedArrayController', $methods) as $method => $raw) {
        $type = ActionAnalysis::fromArray($raw)->returns[0]->type;
        $body = $type instanceof ClassT ? $type->typeArgs[0] : $type;
        $schema = schemaConverter()->convert($body);
        $published[$method] = $schema['properties']['received'] ?? $schema;
    }

    $either = ['type' => ['array', 'object'], 'items' => [], 'additionalProperties' => []];

    expect($published)->toEqual([
        'helper' => $either,
        'json' => $either,
        'constructed' => $either,
        'returned' => $either,
        'nested' => $either,
        'extended' => $either,
        'nullable' => ['type' => ['array', 'object', 'null'], 'items' => [], 'additionalProperties' => []],
        'values' => ['type' => 'array', 'items' => []],
        'anyKey' => $either,
        'nullableValues' => $either,
        // Whatever it holds, no key is anything but an int.
        'numbered' => ['type' => 'array', 'items' => []],
        'named' => ['type' => 'array', 'items' => ['type' => 'string']],
        'settings' => ['type' => 'object', 'additionalProperties' => []],
    ]);
})->group('fixture');
