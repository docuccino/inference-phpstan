<?php

declare(strict_types=1);

use Docuccino\Core\Inference\CallCondition;
use Docuccino\Core\Inference\TypeCondition;
use Docuccino\Inference\PhpStan\Analysis\FluentResponseChain;
use Docuccino\Inference\PhpStan\Analysis\ParameterUse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPStan\Analyser\Scope;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Whether `return $response;` hands a callback's parameter back as it arrived. Every row is a body an
 * application writes in a `respond()` callback. The return judged is the last one that hands back a
 * parameter, followed down through a returned ternary's or `match`'s branches.
 *
 * @return array{Node\Expr|null, list<string>, list<Node>}
 */
function parameterUseBody(string $code): array
{
    $parsed = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php $f = function ($response, $e) {'.$code.'};') ?? [];
    $closure = (new NodeFinder)->findFirstInstanceOf($parsed, Node\Expr\Closure::class);
    assert($closure instanceof Node\Expr\Closure);

    $judged = null;
    foreach ((new NodeFinder)->findInstanceOf($closure->stmts, Node\Stmt\Return_::class) as $return) {
        $expr = $return->expr;
        while ($expr instanceof Node\Expr\Ternary || $expr instanceof Node\Expr\Match_) {
            $expr = $expr instanceof Node\Expr\Ternary ? $expr->else : $expr->arms[count($expr->arms) - 1]->body;
        }
        $judged = $expr instanceof Node\Expr\Variable || $judged === null ? $expr : $judged;
    }

    return [$judged, ['response', 'e'], array_values($closure->stmts)];
}

it('reads a returned parameter as unchanged only where nothing that can run first could change what it sends', function (string $code, ?string $echoed): void {
    [$expr, $parameters, $body] = parameterUseBody($code);

    expect(ParameterUse::echoed($expr, $parameters, $body))->toBe($echoed);
})->with([
    'returned as it arrived' => ['return $response;', 'response'],
    'read, then returned' => ['if ($response->getStatusCode() === 419) { return back(); } return $response;', 'response'],
    'tested for its class' => ['if ($response instanceof \\Illuminate\\Http\\JsonResponse) { return back(); } return $response;', 'response'],
    'a header other than the media type set' => ['$response->headers->set(\'X-Trace\', \'1\'); return $response;', 'response'],
    'a header removed' => ['$response->headers->remove(\'X-Powered-By\'); return $response;', 'response'],
    'a header set through the response' => ['$response->header(\'X-Trace\', \'1\'); return $response;', 'response'],
    'several headers set through the response' => ['$response->withHeaders([\'X-Trace\' => \'1\', \'Vary\' => \'Accept\']); return $response;', 'response'],
    'several headers added to the bag' => ['$response->headers->add([\'X-Trace\' => \'1\']); return $response;', 'response'],
    'the media type among several headers' => ['$response->withHeaders([\'X-Trace\' => \'1\', \'content-type\' => \'text/plain\']); return $response;', null],
    'several headers built elsewhere' => ['$response->withHeaders($headers); return $response;', null],
    'several headers, some spread in' => ['$response->withHeaders([\'X-Trace\' => \'1\', ...$headers]); return $response;', null],
    'returned by the call that sets its headers' => ['return $response->header(\'X-Trace\', \'1\')->withHeaders([\'Vary\' => \'Accept\'])->setPrivate();', 'response'],
    'returned by the call that sets its status' => ['return $response->setStatusCode(500);', null],
    'returned by a call handed what may write to it' => ['return $response->header(\'X-Trace\', \\App\\Trace::of($response));', null],
    'the media type rewritten through the header bag' => ['$response->headers->set(\'Content-Type\', \'text/plain\'); return $response;', null],
    'the media type rewritten in another case' => ['$response->headers->set(\'content-type\', \'text/plain\'); return $response;', null],
    'the media type removed' => ['$response->headers->remove(\'Content-Type\'); return $response;', null],
    'the media type rewritten through the response' => ['$response->header(\'Content-Type\', \'text/plain\'); return $response;', null],
    'a header named by a variable' => ['$response->headers->set($name, \'1\'); return $response;', null],
    'the header bag handed on' => ['$bag = $response->headers; $bag->set(\'Content-Type\', \'text/plain\'); return $response;', null],
    'the status rewritten' => ['$response->setStatusCode(500); return $response;', null],
    'the body rewritten' => ['$response->setContent(\'{}\'); return $response;', null],
    'reassigned' => ['$response = response()->json([]); return $response;', null],
    'written through' => ['$response->original = []; return $response;', null],
    'a method named at run time' => ['$response->{$method}(); return $response;', null],
    // An object is a handle: whatever it is handed to can write through it, and that code is not read here.
    'handed to a function' => ['report($response); return $response;', null],
    'handed to a static helper' => ['\\App\\Problem::decorate($response); return $response;', null],
    'handed to a method of another object' => ['$this->envelope($response); return $response;', null],
    'handed to a constructor' => ['new \\App\\Decorated($response); return $response;', null],
    'aliased, then written through the alias' => ['$alias = $response; $alias->setContent(\'{}\'); return $response;', null],
    'captured by a closure' => ['$fix = function () use ($response) { $response->setContent(\'{}\'); }; $fix(); return $response;', null],
    'every local overwritten by name' => ['extract($data); return $response;', null],
    // Order: what cannot run before the return does not change what it hands back.
    'rewritten only on a branch that returns something else' => ['if ($e) { $response->setContent(\'{}\'); return back(); } return $response;', 'response'],
    'rewritten on a branch that falls through to the return' => ['if ($e) { $response->setContent(\'{}\'); } return $response;', null],
    'rewritten on an elseif beside the return' => ['if ($e) { return $response; } elseif ($x) { $response->setContent(\'{}\'); } return back();', 'response'],
    'handed to a helper on the other branch of the returned ternary' => ['return $e ? \\App\\Problem::from($response) : $response;', 'response'],
    'handed to a helper in the returned ternary\'s condition' => ['return \\App\\Problem::applies($response) ? back() : $response;', null],
    'handed to a helper in another arm of the returned match' => ['return match (true) { $e instanceof \\RuntimeException => \\App\\Problem::from($response), default => $response };', 'response'],
    'rewritten after the return' => ['if ($e) { return $response; } $response->setContent(\'{}\'); return back();', 'response'],
    'rewritten after the return, in a loop around both' => ['foreach ($xs as $x) { if ($x) { return $response; } $response->setContent(\'{}\'); } return back();', null],
    'rewritten in a finally after the return' => ['try { return $response; } finally { $response->setContent(\'{}\'); }', null],
    // An exception the touch throws is caught, and the catch or what follows the try returns the parameter.
    'handed to a helper whose return is caught, the catch returning it' => ['try { return \\App\\Problem::from($response); } catch (\\Throwable) { return $response; }', null],
    'handed to a helper whose return is caught, the return after the try' => ['try { return \\App\\Problem::from($response); } catch (\\Throwable) {} return $response;', null],
    'handed to a helper before a throw that is caught' => ['try { \\App\\Problem::decorate($response); throw new \\RuntimeException; } catch (\\RuntimeException) {} return $response;', null],
    'handed to a helper in a try with only a finally' => ['try { return \\App\\Problem::from($response); } finally { report($e); } return $response;', 'response'],
    'handed to a helper whose throw leaves the try, the return inside it' => ['try { if ($e) { \\App\\Problem::decorate($response); throw new \\RuntimeException; } return $response; } catch (\\RuntimeException) { return back(); }', 'response'],
    'handed to a helper whose throw is caught in a loop around the return' => ['foreach ($xs as $x) { try { if ($x) { \\App\\Problem::decorate($response); throw new \\RuntimeException; } return $response; } catch (\\RuntimeException) {} } return back();', null],
    'handed to a helper in a catch that returns' => ['try { return back(); } catch (\\Throwable) { return \\App\\Problem::from($response); } return $response;', 'response'],
    // Escapes that never name the variable: the argument list, the scope, a name held as a string.
    'the arguments read back' => ['func_get_args()[0]->setContent(\'{}\'); return $response;', null],
    'one argument read back' => ['func_get_arg(0)->setContent(\'{}\'); return $response;', null],
    'the scope compacted by name' => ['\\App\\Problem::decorate(compact(\'response\')); return $response;', null],
    'the whole scope handed on' => ['\\App\\Problem::decorate(get_defined_vars()); return $response;', null],
    'named by a variable variable' => ['$name = \'response\'; $$name->setContent(\'{}\'); return $response;', null],
    'named by an expression' => ['${\'resp\'.\'onse\'}->setContent(\'{}\'); return $response;', null],
    'another parameter returned, named as itself' => ['return $e;', 'e'],
    'a local returned' => ['$other = 1; return $other;', null],
    'no expression returned' => ['return;', null],
]);

it('reads every header-bag method it lists as a reader as one that leaves the headers as they were', function (string $method, array $arguments): void {
    // Stated from the method itself: called on a real header bag, it changes nothing the response sends.
    $bag = new ResponseHeaderBag(['Content-Type' => 'application/json', 'X-Trace' => '1']);
    $before = $bag->all();
    $bag->{$method}(...$arguments);
    expect($bag->all())->toBe($before);

    $literal = implode(', ', array_map(static fn (string $a): string => var_export($a, true), $arguments));
    [$expr, $parameters, $body] = parameterUseBody('$response->headers->'.$method.'('.$literal.'); return $response;');

    expect(ParameterUse::echoed($expr, $parameters, $body))->toBe('response');
})->with(static function (): array {
    $arguments = ['get' => ['X-Trace'], 'has' => ['X-Trace'], 'contains' => ['X-Trace', '1']];
    $rows = [];
    foreach ((new ReflectionClassConstant(ParameterUse::class, 'HEADER_READERS'))->getValue() as $method) {
        $rows[$method] = [$method, $arguments[$method] ?? []];
    }

    return $rows;
});

it('reads a header-bag write it lists as leaving the media type alone only where it names another header', function (string $method): void {
    // Stated from the method itself: naming another header, the media type the response sends stands.
    $bag = new ResponseHeaderBag(['Content-Type' => 'application/json']);
    $method === 'set' ? $bag->set('X-Trace', '1') : $bag->remove('X-Trace');
    expect($bag->get('Content-Type'))->toBe('application/json');

    $other = $method === 'set' ? "'X-Trace', '1'" : "'X-Trace'";
    $media = $method === 'set' ? "'Content-Type', 'text/plain'" : "'Content-Type'";

    [$expr, $parameters, $body] = parameterUseBody('$response->headers->'.$method.'('.$other.'); return $response;');
    expect(ParameterUse::echoed($expr, $parameters, $body))->toBe('response');

    [$expr, $parameters, $body] = parameterUseBody('$response->headers->'.$method.'('.$media.'); return $response;');
    expect(ParameterUse::echoed($expr, $parameters, $body))->toBeNull();
})->with(static fn (): array => (new ReflectionClassConstant(ParameterUse::class, 'HEADER_WRITES'))->getValue());

it('reads a header-bag method it does not list as a change', function (string $call): void {
    [$expr, $parameters, $body] = parameterUseBody('$response->headers->'.$call.'; return $response;');

    expect(ParameterUse::echoed($expr, $parameters, $body))->toBeNull();
})->with([
    'add, which can set the media type' => ['add([\'Content-Type\' => \'application/problem+json\'])'],
    'replace, which can set the media type' => ['replace([\'Content-Type\' => \'application/problem+json\'])'],
    'a method it has never seen' => ['makeSomethingUp()'],
]);

it('reads a call on the response as a reader only by its name: get, is or has, then a capital', function (string $method, ?string $echoed): void {
    [$expr, $parameters, $body] = parameterUseBody('$response->'.$method.'(); return $response;');

    expect(ParameterUse::echoed($expr, $parameters, $body))->toBe($echoed);
})->with([
    'get…' => ['getContent', 'response'],
    'is…' => ['isSuccessful', 'response'],
    'has…' => ['hasVary', 'response'],
    'a prefix without the capital' => ['issue', null],
    'a writer' => ['setNotModified', null],
]);

it('reads a call a response chain documents nothing of as one that leaves its body, status and media type alone', function (string $method, array $arguments): void {
    // Stated from the method itself, called on a real response.
    $response = match (true) {
        method_exists(JsonResponse::class, $method) => new JsonResponse(['message' => 'x'], 422),
        method_exists(RedirectResponse::class, $method) => (new RedirectResponse('https://example.test/', 303))->setSession(new Store('test', new ArraySessionHandler(1))),
        default => new BinaryFileResponse(__FILE__, 206),
    };
    if ($response instanceof RedirectResponse) {
        $response->setRequest(Illuminate\Http\Request::create('/'));
    }
    $sends = static fn (): array => [$response->getStatusCode(), $response->getContent(), $response->headers->get('Content-Type')];
    $before = $sends();
    $response->{$method}(...$arguments);
    if (! str_ends_with($method, 'Fragment')) { // a redirect's page names its target, fragment and all
        expect($sends())->toBe($before);
    }

    [$expr, $parameters, $body] = parameterUseBody('$response->'.$method.'(); return $response;');
    expect(ParameterUse::echoed($expr, $parameters, $body))->toBe('response');
})->with(static function (): array {
    $arguments = [
        'cookie' => [new Cookie('a', 'b')], 'withCookie' => [new Cookie('a', 'b')], 'withoutCookie' => [new Cookie('a', 'b')], 'withException' => [new RuntimeException],
        'setProtocolVersion' => ['1.1'], 'setCharset' => ['utf-8'], 'setCache' => [['max_age' => 5]], 'setMaxAge' => [5], 'setSharedMaxAge' => [5],
        'setTtl' => [5], 'setClientTtl' => [5], 'setStaleIfError' => [5], 'setStaleWhileRevalidate' => [5], 'setEtag' => ['a'],
        'setLastModified' => [new DateTimeImmutable], 'setExpires' => [new DateTimeImmutable], 'setDate' => [new DateTimeImmutable], 'setVary' => ['Accept'],
        'setContentDisposition' => ['attachment'], 'with' => ['a', 'b'], 'withErrors' => [['a' => 'b']], 'withInput' => [['a' => 'b']], 'withCookies' => [[new Cookie('a', 'b')]],
        'withFragment' => ['a'],
    ];
    $rows = [];
    foreach ((new ReflectionClassConstant(FluentResponseChain::class, 'LINKS'))->getValue() as $method => $states) {
        if ($states === (new ReflectionClassConstant(FluentResponseChain::class, 'UNDOCUMENTED'))->getValue()) {
            $rows[$method] = [$method, $arguments[$method] ?? []];
        }
    }
    expect(count($rows))->toBeGreaterThan(20);

    return $rows;
});

it('reads a get/is/has method of a response as a reader only where calling it changes nothing the response sends', function (string $class, string $method): void {
    // Stated from the method itself: called on a response carrying validators the request matches, which is
    // the state in which a method named as a reader could still rewrite it.
    $response = match ($class) {
        JsonResponse::class => new JsonResponse(['message' => 'x'], 422),
        RedirectResponse::class => new RedirectResponse('https://example.test/'),
        default => new $class('{"message":"x"}', 422),
    };
    $response->setEtag('abc');
    $response->headers->set('Content-Type', 'application/problem+json');
    $request = Request::create('/', 'GET', server: ['HTTP_IF_NONE_MATCH' => '"abc"']);

    $sends = static fn (): array => [$response->getStatusCode(), $response->getContent(), $response->headers->allPreserveCase()];
    $before = $sends();
    $arguments = array_map(static fn (ReflectionParameter $p): mixed => match (true) {
        $p->isOptional() => $p->getDefaultValue(),
        (string) $p->getType() === Request::class => $request,
        default => 0,
    }, (new ReflectionMethod($class, $method))->getParameters());
    $response->{$method}(...$arguments);
    $changes = $sends() !== $before;

    [$expr, $parameters, $body] = parameterUseBody('$response->'.$method.'($request); return $response;');

    expect(ParameterUse::echoed($expr, $parameters, $body))->toBe($changes ? null : 'response');
})->with(static function (): array {
    $rows = [];
    foreach ([Symfony\Component\HttpFoundation\Response::class, Response::class, JsonResponse::class, RedirectResponse::class] as $class) {
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isStatic() && preg_match((new ReflectionClassConstant(ParameterUse::class, 'READER'))->getValue(), $method->getName()) === 1) {
                $rows[$class.'::'.$method->getName()] = [$class, $method->getName()];
            }
        }
    }

    // A reflection that stopped finding the readers would pass every row it no longer lists.
    expect(count($rows))->toBeGreaterThan(120);

    return $rows;
});

it('collects the literal-argument calls on a parameter, once each, in source order', function (): void {
    [, $parameters, $body] = parameterUseBody(<<<'PHP'
        if ($response->getStatusCode() === 419) { return back(); }
        if ($e->isFatal() || $response->getStatusCode() === 419) { return $response; }
        $local->is('api/*');
        $response->header($name);
        $response->header(...$names);
        $response->setStatusCode(500);
        return $response->headers->get('X');
    PHP);

    $calls = array_map(
        static fn (Node\Expr\MethodCall $call): string => $call->var instanceof Node\Expr\Variable && is_string($call->var->name) && $call->name instanceof Node\Identifier
            ? $call->var->name.'->'.$call->name->toString()
            : '?',
        ParameterUse::literalCalls($parameters, $body),
    );

    // Not a local's call, not one with a variable, spread or non-string argument, and not one reached
    // through a property: the receiver is a parameter and every argument is written where it is.
    expect($calls)->toBe(['response->getStatusCode', 'e->isFatal']);
});

it('states what a scope proves about each call as the one constant it answers', function (Type $type, bool|int|float|string|null $value): void {
    [, $parameters, $body] = parameterUseBody('if ($request->is(\'api/*\')) { return $response; } return $response;');
    $calls = ParameterUse::literalCalls([...$parameters, 'request'], $body);

    $scope = $this->createStub(Scope::class);
    $scope->method('getType')->willReturn($type);

    $conditions = ParameterUse::conditionsAt($scope, $calls, ['request']);

    expect(array_map(static fn (CallCondition $c): array => $c->toArray(), $conditions))
        ->toBe($value === null ? [] : [['parameter' => 'request', 'method' => 'is', 'arguments' => ['api/*'], 'value' => $value]])
        // Rebound before the return, the scope's answer is about whatever it was rebound to.
        ->and(ParameterUse::conditionsAt($scope, $calls, ['response']))->toBe([]);
})->with([
    'proven true' => [new ConstantBooleanType(true), true],
    'proven false' => [new ConstantBooleanType(false), false],
    'one status' => [new ConstantIntegerType(419), 419],
    'not proven' => [new BooleanType, null],
    'one of two' => [new UnionType([new ConstantIntegerType(419), new ConstantIntegerType(503)]), null],
    'a null, which states nothing' => [new NullType, null],
]);

it('collects the instanceof tests of a parameter against a named class, once each, in source order', function (): void {
    [, $parameters, $body] = parameterUseBody(<<<'PHP'
        if (! $response instanceof \Illuminate\Http\JsonResponse) { return $response; }
        if ($e instanceof \RuntimeException || ! ($response instanceof \Illuminate\Http\JsonResponse)) { return $response; }
        if ($local instanceof \Illuminate\Http\RedirectResponse) { return $response; }
        if ($response instanceof $class) { return $response; }
        if ($response->headers instanceof \Countable) { return $response; }
        return $response instanceof \Illuminate\Http\RedirectResponse ? $response : back();
    PHP);

    $tests = array_map(
        static fn (Node\Expr\Instanceof_ $test): string => ($test->expr instanceof Node\Expr\Variable && is_string($test->expr->name) ? $test->expr->name : '?')
            .' instanceof '.($test->class instanceof Node\Name ? $test->class->toString() : '?'),
        ParameterUse::typeTests($parameters, $body),
    );

    // Not a local, not a class held in a variable, not a value reached through the parameter.
    expect($tests)->toBe([
        'response instanceof Illuminate\\Http\\JsonResponse',
        'e instanceof RuntimeException',
        'response instanceof Illuminate\\Http\\RedirectResponse',
    ]);
});

it('states what a scope proves about each instanceof test as the one boolean it answers', function (Type $type, ?bool $value): void {
    [, $parameters, $body] = parameterUseBody('if (! $response instanceof JsonResponse) { return $response; } return $response;');
    $tests = ParameterUse::typeTests($parameters, $body);

    $scope = $this->createStub(Scope::class);
    $scope->method('getType')->willReturn($type);
    $scope->method('resolveName')->willReturn(JsonResponse::class);

    expect(array_map(static fn (TypeCondition $c): array => $c->toArray(), ParameterUse::typeConditionsAt($scope, $tests, ['response'])))
        ->toBe($value === null ? [] : [['parameter' => 'response', 'class' => JsonResponse::class, 'value' => $value]])
        // Rebound before the return, the scope's answer is about whatever it was rebound to.
        ->and(ParameterUse::typeConditionsAt($scope, $tests, ['e']))->toBe([]);
})->with([
    'proven an instance' => [new ConstantBooleanType(true), true],
    'proven not one' => [new ConstantBooleanType(false), false],
    'not proven' => [new BooleanType, null],
]);

it('holds a parameter as handed only where nothing that can run first could bind its name to another value', function (string $code, bool $held): void {
    $parsed = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php $f = function ($response, $e) {'.$code.'};') ?? [];
    $closure = (new NodeFinder)->findFirstInstanceOf($parsed, Node\Expr\Closure::class);
    assert($closure instanceof Node\Expr\Closure);
    $returns = (new NodeFinder)->findInstanceOf($closure->stmts, Node\Stmt\Return_::class);

    expect(ParameterUse::heldAt($returns[count($returns) - 1], ['response', 'e'], array_values($closure->stmts)))
        ->toBe($held ? ['response', 'e'] : ['e']);
})->with([
    'never written' => ['if ($response instanceof JsonResponse) { return back(); } return $response;', true],
    'rebuilt into the same name' => ['if ($response instanceof JsonResponse) { $response = response(\'\', 404); } return $response;', false],
    'rebuilt in a branch the return is not in' => ['if ($response instanceof JsonResponse) { $response = response(\'\', 404); return $response; } else { return back(); }', true],
    'rebuilt after the return' => ['if ($e) { return back(); } $response = response(\'\'); return $response;', false],
    'unset' => ['unset($response); return back();', false],
    'a foreach binding' => ['foreach ($e as $response) {} return back();', false],
    'destructured into' => ['[$response] = $e; return back();', false],
    'a catch binding' => ['try { return back(); } catch (\\Throwable $response) {} return back();', false],
    // A reference taken may write it later.
    'captured by reference' => ['$f = function () use (&$response) {}; return back();', false],
    'a reference in an array' => ['$all = [&$response]; return back();', false],
    // Evaluated as part of the return, so after the scope the return is read in.
    'an argument to the return itself' => ['return Problem::from($response, $e);', true],
    // A callee taking it by reference is not seen, which would read every `report($e)` as a rebinding.
    'an argument before the return' => ['report($response); return back();', true],
    'captured by value' => ['$f = function () use ($response) {}; return back();', true],
    'an array item by value' => ['$all = [$response]; return back();', true],
    // A call on it is the scope's to forget; the name still holds the object it was handed.
    'written through a call' => ['$response->setStatusCode(500); return back();', true],
    'written through a property' => ['$response->headers = null; return back();', true],
]);

it('holds a property of $this as handed only where nothing that can run first assigns it', function (string $code, bool $held): void {
    $parsed = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php $f = function () {'.$code.'};') ?? [];
    $closure = (new NodeFinder)->findFirstInstanceOf($parsed, Node\Expr\Closure::class);
    assert($closure instanceof Node\Expr\Closure);
    $returns = (new NodeFinder)->findInstanceOf($closure->stmts, Node\Stmt\Return_::class);

    expect(ParameterUse::propertyHeldAt($returns[count($returns) - 1], 'resource', array_values($closure->stmts)))->toBe($held);
})->with([
    'never written' => ['if ($this->resource instanceof Paginator) { return []; } return [\'meta\' => 1];', true],
    'assigned' => ['$this->resource = collect(); return [];', false],
    'assigned in a branch first' => ['if ($x) { $this->resource = collect(); } return [];', false],
    'assigned in a branch the return is not in' => ['if ($x) { $this->resource = collect(); return []; } else { return [1]; }', true],
    'assigned after the return' => ['if ($x) { return [1]; } $this->resource = collect(); return [];', false],
    'compounded' => ['$this->resource .= \'x\'; return [];', false],
    'unset' => ['unset($this->resource); return [];', false],
    'destructured into' => ['[$this->resource] = $pair; return [];', false],
    'a reference taken to it' => ['$held = &$this->resource; return [];', false],
    'a reference in an array' => ['$all = [&$this->resource]; return [];', false],
    'a foreach binding' => ['foreach ($pages as $this->resource) {} return [];', false],
    'bound by reference to another' => ['$this->resource = &$other; return [];', false],
    'another property' => ['$this->other = collect(); return [];', true],
    'the same name on another object' => ['$that->resource = collect(); return [];', true],
    'written through it' => ['$this->resource->items = []; return [];', true],
    'read' => ['$items = $this->resource->all(); return [];', true],
]);

it('reads what the guards on the way to a return require of the parameters, joined as they are written', function (string $code, ?string $required): void {
    $parsed = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php $f = function ($response, $e, $request) {'.$code.'};') ?? [];
    $closure = (new NodeFinder)->findFirstInstanceOf($parsed, Node\Expr\Closure::class);
    assert($closure instanceof Node\Expr\Closure);

    // The return judged is the one handing back `$judged`, or the ternary arm that is `$judged`.
    $at = (new NodeFinder)->findFirst($closure->stmts, static fn (Node $node): bool => ($node instanceof Node\Stmt\Return_ && $node->expr instanceof Node\Expr\Variable && $node->expr->name === 'judged')
        || ($node instanceof Node\Expr\Ternary && (($node->if instanceof Node\Expr\Variable && $node->if->name === 'judged') || ($node->else instanceof Node\Expr\Variable && $node->else->name === 'judged'))));
    assert($at instanceof Node);
    if ($at instanceof Node\Expr\Ternary) {
        $at = $at->if instanceof Node\Expr\Variable && $at->if->name === 'judged' ? $at->if : $at->else;
    }

    $scope = $this->createStub(Scope::class);
    $scope->method('resolveName')->willReturnCallback(static fn (Node\Name $name): string => $name->toString());

    $render = static function (array $tree) use (&$render): string {
        $leaf = static function (array $c): string {
            $read = $c['parameter'].(isset($c['class']) ? ' instanceof '.$c['class'] : '->'.$c['method'].'('.implode(', ', $c['arguments']).')');

            return isset($c['class']) || $c['value'] === true ? $read : '('.$read.' === '.var_export($c['value'], true).')';
        };

        return match (array_key_first($tree)) {
            'all' => '('.implode(' && ', array_map($render, $tree['all'])).')',
            'any' => '('.implode(' || ', array_map($render, $tree['any'])).')',
            'not' => '!'.$render($tree['not']),
            'call', 'type' => $leaf($tree[array_key_first($tree)]),
            default => '?',
        };
    };

    $tree = ParameterUse::reachedWhen($at, $scope, ['response', 'e', 'request'], array_values($closure->stmts));

    expect($tree === null ? null : $render($tree->toArray()))->toBe($required);
})->with([
    'inside a disjunction' => ['if (! $response instanceof JsonResponse || $e instanceof HttpResponseException) { return $judged; } return $response;', '(!response instanceof JsonResponse || e instanceof HttpResponseException)'],
    'past a disjunction that leaves' => ['if (! $request->is(\'api/*\') || ! $response instanceof JsonResponse) { return $response; } return $judged;', '!(!request->is(api/*) || !response instanceof JsonResponse)'],
    'past a negated conjunction that leaves' => ['if (! ($request->is(\'api/*\') && $response instanceof JsonResponse)) { return $response; } return $judged;', '(request->is(api/*) && response instanceof JsonResponse)'],
    'one guard, as the scope proves it too' => ['if (! $request->is(\'api/*\')) { return $judged; } return $response;', '!request->is(api/*)'],
    'past a guard that throws' => ['if ($response->getStatusCode() === 419) { throw new RuntimeException; } return $judged;', '!(response->getStatusCode() === 419)'],
    'a comparison turned around and negated' => ['if (500 !== $response->getStatusCode()) { return $judged; } return $response;', '!(response->getStatusCode() === 500)'],
    'an elseif, after the conditions before it' => ['if ($request->is(\'admin/*\')) { return $response; } elseif ($request->is(\'api/*\') || $e instanceof HttpResponseException) { return $judged; } return $response;', '((request->is(api/*) || e instanceof HttpResponseException) && !request->is(admin/*))'],
    'an else, after every condition' => ['if ($request->is(\'admin/*\')) { return $response; } elseif ($request->is(\'web/*\')) { return $response; } else { return $judged; }', '(!request->is(admin/*) && !request->is(web/*))'],
    'nested ifs, the inner first' => ['if ($request->is(\'api/*\')) { if ($response instanceof JsonResponse || $e instanceof RuntimeException) { return $judged; } } return $response;', '((response instanceof JsonResponse || e instanceof RuntimeException) && request->is(api/*))'],
    'a ternary arm' => ['return $request->is(\'api/*\') || $request->routeIs(\'api.*\') ? $judged : $response;', '(request->is(api/*) || request->routeIs(api.*))'],
    'the other ternary arm' => ['return $request->is(\'api/*\') ? $response : $judged;', '!request->is(api/*)'],
    // An operand nobody can answer from the code stays in its place, so its neighbours decide only what they can.
    'an operand that is not a parameter call' => ['if ($flag || $response instanceof JsonResponse) { return $judged; } return $response;', '(? || response instanceof JsonResponse)'],
    'a call with an argument not a literal' => ['if ($request->is($pattern) || $response instanceof JsonResponse) { return $judged; } return $response;', '(? || response instanceof JsonResponse)'],
    'a comparison with a string, loosely' => ['if ($response->getStatusCode() == \'419\' || $response instanceof JsonResponse) { return $judged; } return $response;', '(? || response instanceof JsonResponse)'],
    // A test or call reads the value as it was handed only where nothing before it changed or rebound it.
    'a response rebound before the guard' => ['$response = back(); if ($response instanceof JsonResponse || $e instanceof HttpResponseException) { return $judged; } return $response;', '(? || e instanceof HttpResponseException)'],
    'a status written before the guard' => ['$response->setStatusCode(500); if ($response->getStatusCode() === 500 || $e instanceof HttpResponseException) { return $judged; } return $response;', '(? || e instanceof HttpResponseException)'],
    'a literal call outside any guard before it' => ['$request->setMethod(\'POST\'); if ($request->is(\'api/*\') || $e instanceof HttpResponseException) { return $judged; } return $response;', '(? || e instanceof HttpResponseException)'],
    'a question an earlier guard asked' => ['if ($request->is(\'admin/*\')) { return $response; } if ($request->is(\'api/*\') || $e instanceof HttpResponseException) { return $judged; } return $response;', '((request->is(api/*) || e instanceof HttpResponseException) && !request->is(admin/*))'],
    // Only an `if` that leaves on every branch says anything about what follows it.
    'past a guard that falls through' => ['if ($request->is(\'api/*\') || $e instanceof HttpResponseException) { report($e); } return $judged;', null],
    'past a guard with an else' => ['if ($request->is(\'api/*\')) { return $response; } else { report($e); } return $judged;', null],
    'no guard at all' => ['return $judged;', null],
]);

it('reads what every return of a long chain of guards requires in time that grows with what it reads, not cubically', function (string $arm): void {
    // An exception handler's respond() callback with one guarded arm per API version, every return asked for:
    // each guard is judged where it stands, which is the same for every return past it, so it is judged once.
    $arms = 150;
    $code = '';
    for ($i = 0; $i < $arms; $i++) {
        $code .= sprintf('if (%s) { return response()->json([\'arm\' => %d], 400); } ', sprintf($arm, $i), $i);
    }
    $closure = (new NodeFinder)->findFirstInstanceOf(
        (new ParserFactory)->createForHostVersion()->parse('<?php $f = function ($response, $e, $request) { '.$code.'return $response; };') ?? [],
        Node\Expr\Closure::class,
    );
    assert($closure instanceof Node\Expr\Closure);
    $body = array_values($closure->stmts);
    $scope = $this->createStub(Scope::class);
    $scope->method('resolveName')->willReturnCallback(static fn (Node\Name $name): string => $name->toString());

    $started = hrtime(true);
    $guarded = 0;
    foreach ((new NodeFinder)->findInstanceOf($body, Node\Stmt\Return_::class) as $return) {
        $guarded += ParameterUse::reachedWhen($return, $scope, ['response', 'e', 'request'], $body) === null ? 0 : 1;
    }
    $seconds = (hrtime(true) - $started) / 1e9;

    // Judging each guard again for every return past it took over a minute here; once each, well under a second.
    expect($guarded)->toBe($arms + 1)
        ->and($seconds)->toBeLessThan(10.0);
})->with([
    'a call on the request' => ['$request->is(\'api/v%d/*\')'],
    'an instanceof test of the exception' => ['$e instanceof \App\Exceptions\Version%dException'],
]);
