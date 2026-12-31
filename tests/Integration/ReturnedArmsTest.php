<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;

/**
 * What each arm answers: its status, the members of its body, and a media type where it states one.
 *
 * @return list<list<mixed>>
 */
function returnedArms(string $action): array
{
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze('app/Http/Controllers/ReturnedArmsController.php', 'App\\Http\\Controllers\\ReturnedArmsController', $action));

    return array_map(static function (ReturnSite $return): array {
        $type = $return->type;
        [$body, $status, $mediaType] = $type instanceof ClassT ? [...$type->typeArgs, null, null, null] : [$type, null, null];

        return array_values(array_filter([
            $type instanceof ClassT && $type->typeArgs === [] ? $type->fqcn : null,
            $status instanceof LiteralT ? $status->value : null,
            $body instanceof ArrayShapeT ? array_map(static fn (ArrayShapeField $field): string => (string) $field->key, $body->fields) : null,
            $mediaType instanceof LiteralT ? $mediaType->value : null,
        ], static fn (mixed $fact): bool => $fact !== null));
    }, $analysis->returns);
}

beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
});

it('answers with each arm of a returned choice between responses', function (string $action, array $arms): void {
    expect(returnedArms($action))->toBe($arms);
})->with([
    'a match' => ['match', [[200, ['status', 'places']], [410, ['reason']], [200, 'text/plain']]],
    'a ternary' => ['ternary', [[204], [200, ['ok']]]],
    // The arm that aborts returns nothing.
    'one in the other' => ['nested', [[204], [202, ['late']]]],
    'a response or a resource' => ['resource', [[451, ['hidden']], ['App\\Http\\Resources\\UserResource']]],
])->group('fixture');

it('leaves a choice between other values the one value it is', function (): void {
    expect(returnedArms('values'))->toBe([[['id', 'name']]]);
})->group('fixture');
