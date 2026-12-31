<?php

declare(strict_types=1);

use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\DType\VoidT;
use Docuccino\Inference\PhpStan\Analysis\FluentResponseChain;
use Docuccino\Inference\PhpStan\Analysis\ResponseShapeRefiner;
use Docuccino\Inference\PhpStan\Support\ScalarFold;
use Docuccino\Inference\PhpStan\Tests\Support\RealScope;
use Docuccino\Inference\PhpStan\Translation\TypeTranslator;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Type;

/*
 * The links the chain reader names. Each must be a setter the framework's responses declare as handing the
 * same object back, or it is a name that can never fire; and each is read against the real engine by the
 * fixture app's chains, so every one must appear in them.
 */

/** @return array<string, string> link name → what it touches */
function fluentChainLinks(): array
{
    return (new ReflectionClassConstant(FluentResponseChain::class, 'LINKS'))->getValue();
}

it('names only setters the framework\'s responses declare as handing themselves back', function (string $name): void {
    $declared = array_values(array_filter(
        ['Illuminate\\Http\\JsonResponse', 'Illuminate\\Http\\Response', 'Illuminate\\Http\\RedirectResponse', 'Symfony\\Component\\HttpFoundation\\BinaryFileResponse'],
        static fn (string $class): bool => method_exists($class, $name),
    ));
    expect($declared)->not->toBe([]);

    foreach ($declared as $class) {
        $method = new ReflectionMethod($class, $name);
        $native = $method->getReturnType();
        $handsBack = ($native instanceof ReflectionNamedType && $native->getName() === 'static')
            || preg_match('/@return\s+(\$this|static)\b/', (string) $method->getDocComment()) === 1;

        expect($handsBack)->toBeTrue();
    }
})->with(static fn (): array => array_keys(fluentChainLinks()));

it('reads every link it names against the real engine', function (string $name): void {
    $chains = '';
    foreach (['ResponseChainController', 'StatementStatusController', 'WebhookReceiptController'] as $controller) {
        $chains .= (string) file_get_contents(dirname(__DIR__, 4).'/tests/fixture-app/src/app/Http/Controllers/'.$controller.'.php');
    }

    expect($chains)->toContain('->'.$name.'(');
})->with(static fn (): array => array_keys(fluentChainLinks()));

it('names a plausible number of links', function (): void {
    expect(count(fluentChainLinks()))->toBeGreaterThanOrEqual(10);
});

/**
 * What a returned chain states, over the installed framework's own reflection: the call it was built on, and each
 * fact a link settles. A fact left as it was is not listed, and one nobody can read is `?`.
 *
 * @return array<string, mixed>|null
 */
function peeledChain(string $expression): ?array
{
    $code = 'use Docuccino\\Inference\\PhpStan\\Tests\\Support\\Fixtures\\ProbeOverridingResponse;'
        .'use Illuminate\\Http\\{JsonResponse, RedirectResponse, Response}; use Symfony\\Component\\HttpFoundation\\BinaryFileResponse;'
        .'function f(JsonResponse $json, Response $plain, RedirectResponse $redirect, BinaryFileResponse $file, ProbeOverridingResponse $own,'
        .' JsonResponse|Response $either, string $text, int $code, bool $flag, array $headers) { return '.$expression.'; }';

    return RealScope::returned($code, static function (Node\Expr $expr, Scope $scope, ReflectionProvider $reflection): ?array {
        $translator = new TypeTranslator;
        $peeled = (new FluentResponseChain(
            $reflection,
            $translator,
            static fn (Node\Expr $status, Scope $scope) => ScalarFold::statusOf($scope->getType($status)),
            static fn (string $class): ?string => array_values(array_intersect([$class, ...(class_parents($class) ?: [])], ResponseShapeRefiner::roots()))[0] ?? null,
            static fn (Type $payload): ?DType => ($read = $translator->translate($payload)) instanceof UnknownT ? null : $read,
        ))->peel($expr, $scope);

        return $peeled === null ? null : array_filter([
            'on' => (new Standard)->prettyPrintExpr($peeled['receiver']),
            'status' => $peeled['statusUnknown'] ? '?' : $peeled['status'],
            'type' => $peeled['contentTypeUnknown'] ? '?' : $peeled['contentType'],
            'body' => $peeled['bodyUnknown'] ? '?' : $peeled['body'],
        ], static fn (mixed $fact): bool => $fact !== null);
    })[0];
}

/** @return array<string, array{string, array<string, mixed>}> link name → a call of it, and the facts it settles */
function fluentChainRows(): array
{
    $settles = [
        'setStatusCode' => ['$json->setStatusCode(202)', ['status' => new LiteralT(202)]],
        'header' => ['$json->header("Content-Type", "application/problem+json")', ['type' => 'application/problem+json']],
        'withHeaders' => ['$json->withHeaders(["Content-Type" => "application/problem+json"])', ['type' => 'application/problem+json']],
        'withoutHeader' => ['$plain->withoutHeader("Content-Type")', ['type' => '?']],
        'setContent' => ['$plain->setContent("")', ['body' => new VoidT]],
        'setData' => ['$json->setData("sent")', ['body' => new LiteralT('sent')]],
        'setJson' => ['$json->setJson("{}")', ['body' => '?']],
        'setEncodingOptions' => ['$json->setEncodingOptions(JSON_FORCE_OBJECT)', ['body' => '?']],
        'setCallback' => ['$json->setCallback("handle")', ['type' => '?', 'body' => '?']],
        'withCallback' => ['$json->withCallback("handle")', ['type' => '?', 'body' => '?']],
        'setNotModified' => ['$plain->setNotModified()', ['status' => new LiteralT(304), 'type' => '?', 'body' => new VoidT]],
    ];
    // What only one kind of response has.
    $of = [
        'deleteFileAfterSend' => '$file', 'setAutoEtag' => '$file', 'setAutoLastModified' => '$file', 'setContentDisposition' => '$file',
        'with' => '$redirect', 'withErrors' => '$redirect', 'withInput' => '$redirect', 'withCookies' => '$redirect', 'withFragment' => '$redirect', 'withoutFragment' => '$redirect',
    ];
    foreach (fluentChainLinks() as $name => $touches) {
        $settles[$name] ??= [($of[$name] ?? '$json').'->'.$name.'()', $touches === 'undocumented' ? [] : ['no row says what this settles' => true]];
    }

    return $settles;
}

it('settles with each link the facts the installed framework lets it touch, and no other', function (string $call, array $facts): void {
    expect(peeledChain($call))->toEqual(['on' => strstr($call, '->', true)] + $facts);
})->with(static fn (): array => fluentChainRows());

it('settles nothing it cannot read, and says so of that fact alone', function (string $call, array $facts): void {
    expect(peeledChain($call))->toEqual($facts);
})->with([
    'a status decided at run time' => ['$json->setStatusCode($code)', ['on' => '$json', 'status' => '?']],
    'no status at all' => ['$json->setStatusCode(...$headers)', ['on' => '$json', 'status' => '?']],
    'another header' => ['$json->header("X-Total", $text)', ['on' => '$json']],
    'a header nobody can name' => ['$json->header($text, "text/csv")', ['on' => '$json', 'type' => '?']],
    'a media type nobody can read' => ['$json->header("Content-Type", $text)', ['on' => '$json', 'type' => '?']],
    // Added beside the first, a second Content-Type is not the one a client reads.
    'a media type that does not replace' => ['$json->header("Content-Type", "text/csv", false)', ['on' => '$json', 'type' => '?']],
    'a media type that may not replace' => ['$json->header("Content-Type", "text/csv", $flag)', ['on' => '$json', 'type' => '?']],
    'headers made elsewhere' => ['$json->withHeaders($headers)', ['on' => '$json', 'type' => '?']],
    'data nobody can read' => ['$json->setData()', ['on' => '$json', 'body' => '?']],
    // Any of the three may have been changed.
    'a method chosen at run time' => ['$json->{$text}()', ['on' => '$json', 'status' => '?', 'type' => '?', 'body' => '?']],
    'a setter it does not name' => ['$file->setChunkSize(1024)', ['on' => '$file', 'status' => '?', 'type' => '?', 'body' => '?']],
    'a setter the application wrote over the framework\'s' => ['$own->setStatusCode(202)', ['on' => '$own', 'status' => '?', 'type' => '?', 'body' => '?']],
    'one it left alone' => ['$own->header("Content-Type", "text/csv")', ['on' => '$own', 'type' => 'text/csv']],
]);

it('lets the last call to settle a fact have it', function (string $call, array $facts): void {
    expect(peeledChain($call))->toEqual($facts);
})->with([
    'two statuses' => ['$json->setStatusCode(201)->setStatusCode(202)', ['on' => '$json', 'status' => new LiteralT(202)]],
    'a status nobody can read, last' => ['$json->setStatusCode(201)->setStatusCode($code)', ['on' => '$json', 'status' => '?']],
    'one nobody can read, first' => ['$json->setStatusCode($code)->setStatusCode(202)', ['on' => '$json', 'status' => new LiteralT(202)]],
    'each fact by its own link' => ['$json->setData("sent")->setMaxAge(60)->header("Content-Type", "text/csv")->setStatusCode(202)', ['on' => '$json', 'status' => new LiteralT(202), 'type' => 'text/csv', 'body' => new LiteralT('sent')]],
    'on the call that made it' => ['(new JsonResponse([]))->setStatusCode(202)', ['on' => 'new \\Illuminate\\Http\\JsonResponse([])', 'status' => new LiteralT(202)]],
]);

it('reads one class assigned on two branches as that class, whatever each was built with', function (): void {
    expect(peeledChain('($flag ? new JsonResponse("a") : new JsonResponse(1, 201))->setStatusCode(202)'))->toHaveKey('status', new LiteralT(202));
});

it('reads no chain where nothing hands a response back', function (string $expression): void {
    expect(peeledChain($expression))->toBeNull();
})->with([
    'a response alone' => ['$json'],
    'a call on something else' => ['collect([])->values()'],
    'one of two classes' => ['$either->setStatusCode(202)'],
    'a call that answers with something else' => ['$json->getData()'],
    'a method the installed framework does not have' => ['$json->setTeapot()'],
    'a call not made' => ['$json->setStatusCode(...)'],
]);
