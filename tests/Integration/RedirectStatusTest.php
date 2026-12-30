<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;

/**
 * A redirect is sent with the status its call names: `redirect()->to($url, 301)` answers 301, which is a
 * fact the bare `RedirectResponse` cannot state, so the document could only say "some 3xx". Every spelling
 * that takes a status reads it at the parameter the installed signature names `status`, as a stream's is
 * ({@see StreamStatusTest}).
 */
beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
});

/** The actions of the fixture that redirect and pass no status. */
const REDIRECT_STATUS_UNSTATED = [
    'plain',
    'plainTo',
    'plainAway',
    'plainRoute',
    'plainSigned',
    'plainAction',
    'plainIntended',
    'plainRefresh',
    'plainFacade',
    'plainBack',
    'plainToRoute',
    'plainFactory',
    'plainConstructed',
    'plainFlash',
];

/** @return array<string, array<string, mixed>> */
function redirectStatusAnalyses(): array
{
    static $analyses = null;

    return $analyses ??= FixtureRunner::analyzeMany(
        'app/Http/Controllers/RedirectStatusController.php',
        'App\\Http\\Controllers\\RedirectStatusController',
        ['helper', 'to', 'route', 'facade', 'back', 'toRoute', 'factory', 'constructed', 'helperStatus', 'unread', 'spread', 'handed', 'plainSubclass', 'restated', 'restatedAbove', ...REDIRECT_STATUS_UNSTATED, 'stated'],
    );
}

function redirectStatusReturn(string $method): DType
{
    $returns = ActionAnalysis::fromArray(redirectStatusAnalyses()[$method])->returns;
    expect($returns)->toHaveCount(1);

    return $returns[0]->type;
}

const REDIRECT_STATUS_CLASS = 'Illuminate\\Http\\RedirectResponse';

it('carries the status a redirect is sent with', function (string $method, int $status): void {
    expect(redirectStatusReturn($method))->toEqual(new ClassT(REDIRECT_STATUS_CLASS, [new UnknownT('payload not folded'), new LiteralT($status)]));
})->with([
    'redirect($url, 301)' => ['helper', 301],
    'redirect()->to($url, 301)' => ['to', 301],
    'redirect()->route($name, [], 308)' => ['route', 308],
    'Redirect::to($url, 301)' => ['facade', 301],
    'back(303)' => ['back', 303],
    'to_route($name, [], 308)' => ['toRoute', 308],
    'response()->redirectTo($url, 307)' => ['factory', 307],
    'new RedirectResponse($url, 301)' => ['constructed', 301],
    '$this->moved(308)' => ['helperStatus', 308],
])->group('fixture');

it('carries the 302 Laravel sends where the call passes no status, or passes that', function (string $method): void {
    // Each parameter Laravel names `status` defaults to 302, `Redirector::back()` to `ResponseFactory::redirectTo()`.
    expect(redirectStatusReturn($method))->toEqual(new ClassT(REDIRECT_STATUS_CLASS, [new UnknownT('payload not folded'), new LiteralT(302)]));
})->with([...REDIRECT_STATUS_UNSTATED, 'stated'])->group('fixture');

it('claims no status where the one the call states cannot be read', function (string $method): void {
    expect(redirectStatusReturn($method)->typeArgs[1] ?? null)->toBeInstanceOf(UnknownT::class);
})->with([
    'read off the request' => ['unread'],
    'perhaps in a spread' => ['spread'],
])->group('fixture');

it('leaves a redirect a collaborator hands back as the bare class', function (): void {
    expect(redirectStatusReturn('handed'))->toEqual(new ClassT(REDIRECT_STATUS_CLASS));
})->group('fixture');

it('carries the 302 of a redirect class that leaves how it is sent alone', function (): void {
    expect(redirectStatusReturn('plainSubclass'))->toEqual(new ClassT('App\\Http\\Responses\\LandingResponse', [new UnknownT('payload not folded'), new LiteralT(302)]));
})->group('fixture');

it('claims no status for a redirect class that may replace the one it was built with', function (string $method, string $class): void {
    // `prepare()` runs as the response is sent, after every status written where it is built.
    expect(redirectStatusReturn($method))->toEqual(new ClassT($class));
})->with([
    'in a method of its own' => ['restated', 'App\\Http\\Responses\\SeeOtherResponse'],
    'in a parent\'s, and built with 301' => ['restatedAbove', 'App\\Http\\Responses\\SignedOutResponse'],
])->group('fixture');
