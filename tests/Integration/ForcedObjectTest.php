<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;

/**
 * JSON bodies handed their encoding options beside the data (`app/Http/Controllers/ForcedObjectController.php`).
 * Each expected type is that of the body the action's own response sends, read off `getContent()`:
 * `JSON_FORCE_OBJECT` makes `[]` a `{}` and `["Ada"]` a `{"0":"Ada"}`, at every depth.
 */
beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
});

it('publishes a body as its encoding options send it', function (): void {
    $names = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];
    $list = ['type' => 'array', 'items' => ['type' => 'string']];
    $expected = [
        'empty' => ['type' => 'object'],
        'listed' => $names,
        'tuple' => ['type' => 'object', 'properties' => ['0' => ['type' => 'string', 'const' => 'Ada'], '1' => ['type' => 'integer', 'const' => 7]], 'required' => ['0', '1']],
        'nested' => [
            'type' => 'object',
            'properties' => [
                'ids' => ['type' => 'object'],
                'rows' => ['type' => 'object', 'properties' => ['0' => ['type' => 'object', 'properties' => ['names' => $names], 'required' => ['names']]], 'required' => ['0']],
                'total' => ['type' => 'integer', 'const' => 1],
            ],
            'required' => ['ids', 'rows', 'total'],
        ],
        'listsInLists' => [
            'type' => 'object',
            'properties' => ['0' => ['type' => 'object', 'properties' => ['0' => $names], 'required' => ['0']], '1' => ['type' => 'object']],
            'required' => ['0', '1'],
        ],
        'chunked' => ['type' => 'object', 'additionalProperties' => $names],
        'named' => $names,
        'facade' => $names,
        'constructed' => $names,
        'constructedEmpty' => ['type' => 'object'],
        'subclass' => $names,
        'inheritedConstructor' => $names,
        'helper' => $names,
        'keyed' => ['type' => 'object', 'properties' => ['queued' => ['type' => 'boolean', 'const' => true], 'by' => ['type' => 'string', 'const' => 'Ada']], 'required' => ['queued', 'by']],
        'scalar' => ['type' => 'string', 'const' => 'queued'],
        'pretty' => $list,
        // An object or a list, whichever the options are.
        'chosen' => null,
        'symfony' => $list,
    ];

    $published = [];
    foreach (FixtureRunner::analyzeMany('app/Http/Controllers/ForcedObjectController.php', 'App\\Http\\Controllers\\ForcedObjectController', array_keys($expected)) as $method => $raw) {
        $response = ActionAnalysis::fromArray($raw)->returns[0]->type;
        assert($response instanceof ClassT);
        $body = $response->typeArgs[0];
        $published[$method] = $body instanceof UnknownT ? null : schemaConverter()->convert($body);
    }

    expect($published)->toEqual($expected);
})->group('fixture');
