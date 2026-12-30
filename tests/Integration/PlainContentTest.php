<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;

/**
 * Plain responses whose content is set after they are made, or is JSON the action encoded itself
 * (`app/Http/Controllers/PlainContentController.php`). Laravel labels one `application/json` only where it morphs
 * the content or a header says so, and sends anything else as `text/html` or under the label stated; a client
 * decodes JSON text to what was encoded. Null is a body of a shape nothing read, or no label stated.
 */
beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
});

it('publishes a plain response under the media type it is sent with, as what a client reads there', function (): void {
    $text = static fn (string $value): array => ['type' => 'string', 'const' => $value];
    $id = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'const' => 7]], 'required' => ['id']];
    $expected = [
        // Whatever the cache holds: an array is JSON and a string is not.
        'setCached' => ['*/*', null],
        'localCached' => ['*/*', null],
        // Bytes or `false`, neither of which is morphed.
        'setFile' => ['image/png', null],
        'setText' => ['text/html', $text('The export has expired.')],
        'setTextLabelled' => ['text/csv', $text('id,name')],
        'setArray' => ['application/json', ['type' => 'object', 'properties' => ['error' => $text('expired')], 'required' => ['error']]],
        'headersFromRequest' => ['*/*', $text('expired')],
        'encodedPretty' => ['application/problem+json; charset=utf-8', $id],
        'encodedSymfony' => ['application/json', $id],
        // An object, though a list is what was encoded.
        'encodedForced' => ['application/json', null],
        'encodedText' => ['text/html', null],
        'modelJson' => ['application/json', null],
        'literalJson' => ['application/json', null],
        'labelledAfter' => ['application/json', null],
        'helperLabelled' => ['application/json', null],
        // A JSON response encodes the string it is handed.
        'jsonString' => [null, $text('queued')],
    ];

    $published = [];
    foreach (FixtureRunner::analyzeMany('app/Http/Controllers/PlainContentController.php', 'App\\Http\\Controllers\\PlainContentController', [...array_keys($expected), 'encoded']) as $method => $raw) {
        $response = ActionAnalysis::fromArray($raw)->returns[0]->type;
        assert($response instanceof ClassT);
        $label = $response->typeArgs[2] ?? null;
        $body = $response->typeArgs[0];
        $published[$method] = [$label instanceof LiteralT ? $label->value : null, $body instanceof UnknownT ? null : schemaConverter()->convert($body)];
    }

    $encoded = $published['encoded'];
    unset($published['encoded']);

    expect($published)->toEqual($expected)
        ->and($encoded[0])->toBe('application/json')
        ->and($encoded[1]['type'] ?? null)->toBe('object')
        ->and(array_keys($encoded[1]['properties'] ?? []))->toBe(['id', 'tags']);
})->group('fixture');
