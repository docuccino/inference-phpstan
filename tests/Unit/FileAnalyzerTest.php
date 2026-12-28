<?php

declare(strict_types=1);

use Docuccino\Inference\PhpStan\Analysis\FileAnalyzer;
use Docuccino\Inference\PhpStan\Runtime\FileWalks;
use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Keeping\Kept;
use Docuccino\Inference\PhpStan\Tests\Support\ScriptedRuntimeAdapter;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InArrowFunctionNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\ClosureType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPUnit\Framework\MockObject\Stub;

/**
 * In-process mechanics coverage for {@see FileAnalyzer}: the harvest/collection is driven by a
 * controllable adapter (the node WATCHING itself — pairing returns/closures/assignments with scope — is
 * real-engine behaviour, proven by the --group=fixture suites). Here a no-emit adapter exercises the
 * memoisation and empty-collection paths deterministically.
 */
function fileAnalyzerOn(ScriptedRuntimeAdapter $adapter): FileAnalyzer
{
    return new FileAnalyzer($adapter, new FileWalks($adapter));
}

/**
 * An analyzer over a scripted `[node, scope]` pass, so the harvest callback can be driven over the shapes
 * the write half reads without a container to resolve them.
 *
 * @param  list<array{Node, Scope}>  $nodes
 */
function fileAnalyzerOverNodes(array $nodes): FileAnalyzer
{
    return fileAnalyzerOn(new ScriptedRuntimeAdapter(['/x.php' => $nodes]));
}

/** The expression `<code>` parses to, so a test names the shape it drives as the PHP it stands for. */
function fileAnalyzerExpr(string $code): Node\Expr
{
    $stmts = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php '.$code.';');
    $stmt = $stmts[0] ?? null;

    return $stmt instanceof Node\Stmt\Expression
        ? $stmt->expr
        : throw new RuntimeException('not an expression statement: '.$code);
}

/**
 * A scope in `$function` whose every type resolution throws the way PHPStan does when it cannot answer.
 * `createStub()` is protected on the test case, so the caller makes the stub and this arms it.
 */
function fileAnalyzerFailingScope(Stub&Scope $scope, string $function): Scope
{
    $scope->method('getFunctionName')->willReturn($function);
    $scope->method('getType')->willThrowException(new ShouldNotHappenException('cannot resolve'));
    $scope->method('getMethodReflection')->willThrowException(new ShouldNotHappenException('cannot resolve'));

    return $scope;
}

/** A source file of the test's own, named for it alone and removed when the process ends. */
function fileAnalyzerScratch(string $source): string
{
    $file = sys_get_temp_dir().'/docuccino-closure-lines-'.getmypid().'-'.md5($source).'.php';
    file_put_contents($file, $source);
    register_shutdown_function(static fn () => @unlink($file));

    return $file;
}

it('harvests methods, closures and assignments off one pass per normalised file', function (): void {
    $adapter = new ScriptedRuntimeAdapter;
    $analyzer = fileAnalyzerOn($adapter);

    // Whichever harvest is asked for first pays the one pass; the no-emit adapter collects nothing.
    expect($analyzer->analyze('/x.php'))->toBe([])
        ->and($analyzer->closures('/x.php'))->toBe([])
        ->and($analyzer->arrows('/x.php'))->toBe([])
        ->and($analyzer->arrayAssignments('/x.php'))->toBe([])
        ->and($analyzer->localAssignments('/x.php'))->toBe([])
        ->and($adapter->totalPasses)->toBe(1);

    // Re-access hits the per-file cache — no further passes.
    expect($analyzer->analyze('/x.php'))->toBe([])
        ->and($analyzer->closures('/x.php'))->toBe([])
        ->and($analyzer->arrows('/x.php'))->toBe([])
        ->and($analyzer->arrayAssignments('/x.php'))->toBe([])
        ->and($analyzer->localAssignments('/x.php'))->toBe([])
        ->and($adapter->totalPasses)->toBe(1);
});

it('answers for no method the file does not declare', function (): void {
    // The lookup a caller with a class in hand makes, and the by-name one a closure-based caller makes.
    // A file declaring nothing answers neither — which is the `inference.method-not-found` degradation,
    // not a body borrowed from somewhere else.
    $adapter = new ScriptedRuntimeAdapter;
    $analyzer = fileAnalyzerOn($adapter);

    expect($analyzer->method('/x.php', 'App\\Renderer', 'render'))->toBeNull()
        ->and($analyzer->method('/x.php', null, 'render'))->toBeNull()
        // Both went through the one memoised harvest.
        ->and($adapter->totalPasses)->toBe(1);
});

it('retires only the failing scope when the write harvest throws mid-walk', function (): void {
    // A real MethodReturnStatementsNode needs a container to exist, so what this pins is the other half of
    // the guarantee: the walk that feeds the method and closure harvests runs to its end, and the harvest
    // the methods reader calls returns instead of throwing.
    $analyzer = fileAnalyzerOverNodes([
        [fileAnalyzerExpr('$body = [1]'), fileAnalyzerFailingScope($this->createStub(Scope::class), 'render')],
        // Resolving this callee is where PHPStan throws — one `$body` argument gets past the pre-scan.
        [fileAnalyzerExpr('$this->helper->fill($body)'), fileAnalyzerFailingScope($this->createStub(Scope::class), 'render')],
        [fileAnalyzerExpr('$kept = [2]'), fileAnalyzerFailingScope($this->createStub(Scope::class), 'other')],
    ]);

    expect($analyzer->analyze('/x.php'))->toBe([])
        ->and($analyzer->closures('/x.php'))->toBe([])
        // Vague but true: the scope whose writes could not be read keeps no local worth folding — the entry
        // is present and retired, the same answer a second write to `$body` would have left.
        ->and($analyzer->localAssignments('/x.php')['render'] ?? null)->toBe(['body' => null])
        // The nodes after the failure were still walked, so an unrelated scope answers as before.
        ->and($analyzer->localAssignments('/x.php')['other']['kept'] ?? null)->not->toBeNull()
        // Array initialisers are provenance only, so they stand — as they do for any other retired local.
        ->and($analyzer->arrayAssignments('/x.php')['render']['body'] ?? null)->toBeInstanceOf(Node\Expr\Array_::class);
});

it('resolves no callee for a call that passes no plain variable', function (): void {
    // The pre-scan: nothing a by-reference parameter could bind to, so the callee is never resolved — which
    // a scope that throws on every resolution is what proves. The assignment therefore stands.
    $analyzer = fileAnalyzerOverNodes([
        [fileAnalyzerExpr('$body = [1]'), fileAnalyzerFailingScope($this->createStub(Scope::class), 'render')],
        [fileAnalyzerExpr('$this->helper->fill([2], ...$rest)'), fileAnalyzerFailingScope($this->createStub(Scope::class), 'render')],
        [fileAnalyzerExpr('$this->helper->fill(...)'), fileAnalyzerFailingScope($this->createStub(Scope::class), 'render')],
    ]);

    expect($analyzer->localAssignments('/x.php')['render']['body'] ?? null)->not->toBeNull();
});

it('finds a closure at the line reflection gives it, and none where a line declares two', function (): void {
    // Reflection places a closure on its keyword, the parser on its attribute or `static`: the offset
    // answered is where the parser starts the ONE closure whose keyword is on the line asked about.
    $source = <<<'PHP'
        <?php
        return [
            'attributed' => #[\Deprecated]
                function () {},
            'static' => static
                fn () => 1,
            'nested' => fn () => fn () => 2,
        ];
        PHP;
    $file = fileAnalyzerScratch($source);
    /** @var array<string, Closure> $closures */
    $closures = require $file;
    $line = static fn (string $key): int => (int) (new ReflectionFunction($closures[$key]))->getStartLine();
    $analyzer = fileAnalyzerOn(new ScriptedRuntimeAdapter);

    expect($analyzer->closureAt($file, $line('attributed')))->toBe(strpos($source, '#[\Deprecated]'))
        ->and($analyzer->closureAt($file, $line('static')))->toBe(strpos($source, "static\n"))
        ->and($analyzer->closureAt($file, $line('nested')))->toBeNull()
        ->and($analyzer->closureAt($file, 1))->toBeNull()
        // The count the declined route's warning names: two on one line is the one cause an author can fix.
        ->and($analyzer->closuresDeclaredOn($file, $line('nested')))->toBe(2)
        ->and($analyzer->closuresDeclaredOn($file, $line('static')))->toBe(1)
        ->and($analyzer->closuresDeclaredOn($file, 1))->toBe(0)
        // Found in the source, but the pass harvested no body for it: nothing to answer with.
        ->and($analyzer->callableAtLine($file, $line('static')))->toBeNull()
        ->and($analyzer->callableAtLine($file, $line('nested')))->toBeNull();
});

it('reads an arrow function at its line as the arrow, its one expression the return', function (): void {
    // A closure route written with `fn` is located as a full one is. The analyser hangs no throw points on
    // an arrow, so the engine reads its throws off the declaration it is handed: that has to be the arrow.
    $source = "<?php\nreturn fn (int \$id, \$query) => find(\$id);\n";
    $file = fileAnalyzerScratch($source);
    $arrow = (new NodeFinder)->findFirstInstanceOf((new ParserFactory)->createForHostVersion()->parse($source) ?? [], Node\Expr\ArrowFunction::class);
    assert($arrow instanceof Node\Expr\ArrowFunction);
    $scope = $this->createStub(Scope::class);
    // PHPStan 2.4 takes a third argument, whether the arrow is a generator, which earlier minors have no use for.
    $node = (new ReflectionClass(InArrowFunctionNode::class))->newInstance(new ClosureType, $arrow, false);
    $adapter = new ScriptedRuntimeAdapter([$file => [[$node, $scope]]]);
    $analyzer = fileAnalyzerOn($adapter);
    // The return is typed in the scope the walk paired with the arrow's inside, stabilised as every scope is.
    $inside = $adapter->stableScope($scope);

    $body = $analyzer->callableAtLine($file, 2);

    expect($analyzer->arrows($file))->toBe([$arrow->getStartFilePos() => [$arrow, $inside]])
        ->and($body?->declaration)->toBe($arrow)
        ->and($body?->returns)->toBe([['expr' => $arrow->expr, 'scope' => $inside, 'at' => $arrow->expr]])
        ->and($body?->nodes)->toBe([$arrow->expr])
        ->and($body?->parameters)->toBe(['id', 'query']);
});

it('finds no closure in a file it cannot read or parse', function (): void {
    $broken = fileAnalyzerScratch('<?php $f = function () {');
    $analyzer = fileAnalyzerOn(new ScriptedRuntimeAdapter);

    expect($analyzer->closureAt($broken, 1))->toBeNull()
        ->and($analyzer->closureAt($broken.'.missing', 1))->toBeNull();
});

it('holds a read only while nothing after it may have changed what it gives', function (string $code, string $read, string $variable, bool $member, bool $holds): void {
    $source = '<?php '.$code.';';
    $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
    $scope = fileAnalyzerFailingScope($this->createStub(Scope::class), 'render');
    $analyzer = fileAnalyzerOverNodes(array_map(
        static fn (Node $node): array => [$node, $scope],
        (new NodeFinder)->find($statements, static fn (Node $node): bool => true),
    ));
    $after = (int) strpos($source, $read) + strlen($read) - 1;

    expect($analyzer->readHolds('/x.php', 'render', $after, $variable, $member))->toBe($holds);
})->with([
    'the same member read again' => ['$s = $r->getStatusCode(); $t = $r->getStatusCode()', '$r->getStatusCode()', 'r', true, true],
    'other members read after it' => ['$s = $p->status(); $t = $p->title(); $u = $p?->value', '$p->status()', 'p', true, true],
    'a change made before the read' => ['$r->setStatusCode(503); $s = $r->getStatusCode()', '$r->getStatusCode()', 'r', true, true],
    'a call with arguments after it' => ['$s = $r->getStatusCode(); $r->setStatusCode(503)', '$r->getStatusCode()', 'r', true, false],
    'a nullsafe call with arguments after it' => ['$s = $r->getStatusCode(); $r?->setStatusCode(503)', '$r->getStatusCode()', 'r', true, false],
    'the object handed on after it' => ['$s = $r->getStatusCode(); handle($r)', '$r->getStatusCode()', 'r', true, false],
    // A scope that types nothing names no method these calls run, so nothing says they kept the object.
    'a call with arguments no type resolves' => ['$s = $r->getStatusCode(); $r->getData(true)', '$r->getStatusCode()', 'r', true, false],
    'its class tested after it' => ['$s = $r->getStatusCode(); $j = $r instanceof JsonResponse', '$r->getStatusCode()', 'r', true, true],
    'the property written after it' => ['$s = $r->status; $r->status = 503', '$r->status', 'r', true, false],
    'the property incremented after it' => ['$s = $r->status; $r->status++', '$r->status', 'r', true, false],
    'unset after it' => ['$s = $r->status; unset($r->status)', '$r->status', 'r', true, false],
    'the variable read again, or handed on' => ['$s = $code; $t = $code; handle($code)', '$s = $code', 'code', false, true],
    'the variable written after it' => ['$s = $code; $code = 503', '$s = $code', 'code', false, false],
    'an offset of it written after it' => ['$s = $code; $code[0] = 5', '$s = $code', 'code', false, false],
]);

it('says whether a call made on a variable, or handed it, keeps the object it holds', function (string $code, string $mention, bool $kept): void {
    // What a returned response's later statements did to it: a reader leaves it as it was built, a setter
    // does not, and a call the walk never typed says nothing either way.
    $source = '<?php '.$code.';';
    $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
    $scope = $this->createStub(Scope::class);
    $scope->method('getFunctionName')->willReturn('render');
    $scope->method('getType')->willReturnCallback(static fn (Node\Expr $expr): Type => match ($expr instanceof Node\Expr\Variable ? $expr->name : null) {
        'kept' => new ObjectType(Kept::class),
        'response' => new ObjectType('Symfony\\Component\\HttpFoundation\\Response'),
        default => new IntegerType,
    });
    $walked = (new NodeFinder)->find($statements, static fn (Node $node): bool => true);
    $analyzer = fileAnalyzerOverNodes(array_map(static fn (Node $node): array => [$node, $scope], $walked));
    $at = (int) strpos($source, $mention);
    $madeOn = (new NodeFinder)->findFirst($walked, static fn (Node $node): bool => $node instanceof Node\Expr\MethodCall && $node->var->getStartFilePos() === $at);

    expect($analyzer->keepsAt('/x.php', $at, $madeOn instanceof Node\Expr\MethodCall ? $madeOn : null))->toBe($kept);
})->with([
    'a reader taking arguments' => ['$kept->decoded(true)', '$kept', true],
    'a setter taking arguments' => ['$kept->restated(503)', '$kept', false],
    'a reader taking none' => ['$response->getStatusCode()', '$response', true],
    'a setter taking none' => ['$response->setNotModified()', '$response', false],
    'nothing made on it at that offset' => ['$other = 1; $kept', '$kept', false],
]);

it('finds no body around an offset in a file the walk harvested none from', function (): void {
    expect(fileAnalyzerOn(new ScriptedRuntimeAdapter)->bodyAround('/x.php', 10))->toBeNull();
});
