<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Throwing;

use Closure;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\ArgumentSlots;
use Docuccino\Core\Inference\ComponentDeclaration;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\Frame;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\ThrowConfidence;
use Docuccino\Core\Inference\ThrowDisposition;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Inference\PhpStan\Analysis\CallableBody;
use Docuccino\Inference\PhpStan\Analysis\FileAnalyzer;
use Docuccino\Inference\PhpStan\Analysis\ParamAccessor;
use Docuccino\Inference\PhpStan\Support\ProjectFilter;
use Docuccino\Inference\PhpStan\Trace\Callee;
use Docuccino\Inference\PhpStan\Trace\CalleeResolver;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ThrowPoint;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Throwable;

/**
 * The 3-layer exception-flow engine (docs/design/inference-embedding.md §6):
 *
 *   1. PHPStan throw points. Drop `!isExplicit()` ones — they're bare `Throwable`, or `never` where a catch
 *      took every class the callee declares. Do NOT filter on `canContainAnyThrowable`: nearly every point
 *      flags it, signal included.
 *   2. {@see KnownThrowers}, keyed on callee name — enriches explicit stubbed points with a status, and
 *      rescues still-implicit forwarders (static `findOrFail`) at `likely` confidence. Gated on the
 *      RESOLVED callee, so a name-keyed guess never overrules a body we can read ({@see applyRegistry}).
 *   3. Bounded descent (depth 3) into project callees with no `@throws`, cycle-guarded. The vendor-file
 *      gate, not depth, does the real containment.
 *
 * Every layer drops what a `catch` on the path takes, read off the source ({@see EnclosingCatches}) rather
 * than off a point's type, which for an undeclared call differs by PHPStan minor. A backed enum's `from()`
 * handed a constant keeps only what that value can throw ({@see EnumLookup}).
 *
 * A status comes from {@see KnownThrowers} where a name-keyed entry has one, and otherwise from what an
 * `HttpException` subclass sets on itself ({@see SubclassStatus}) or, for a class that sets none, from
 * the construction THIS throw makes — the arguments of a `throw new X(…)`, or the `new` inside the static
 * factory it names ({@see FactoryStatus}). A throw whose point carries no construction because a callee
 * DECLARED it is read one hop on, off that callee's own `throw` ({@see inDeclaringCallee()}): a `@throws`
 * says which class, never which status. What is left — a throw inside a closure the callee runs, one
 * written in a trait and declared at the caller, a rethrow — falls back to the status every construction
 * the class writes of itself agrees on. Only when none of them speaks is the answer the 500 that means
 * "not an HTTP error at all" — which is the fallback {@see ThrowSignal} reads to tell an API error from
 * vendor plumbing.
 *
 * An `HttpResponseException` the code builds — the framework's own or an application's subclass of it — and a
 * response handed to `abort()`, are not errors to render: the framework sends the response they carry as it
 * is, so that response is read as a return of the body the throw is written in would be
 * ({@see carriedResponses()}) and no exception is reported for it.
 *
 * A throw with no status that the application raises only where its own guarantees fail — PHP's
 * `LogicException` family, or one reached only past a failed type test ({@see Assertions}) — is an
 * `assertion`, whether it is written at the action, in a helper it descends into, or handed to `throw_if()`.
 *
 * Result identity is `(fqcn, httpStatusHint)` — two aborts (403/404) are two responses, so never dedupe by
 * FQCN alone. Vendor-declared 500-class exceptions are demoted to `internal`; dropped bare-`Throwable`
 * noise is discarded silently — how much of it there was says nothing about the API, and nothing the
 * author writes would change it.
 *
 * @phpstan-import-type StatedRead from ThrowSiteStatus
 *
 * @internal
 */
final class ThrowAnalyzer
{
    private const HTTP_RESPONSE_EXCEPTION = CarriedResponses::EXCEPTION;

    /** @var array<string, true> */
    private array $visitedFiles = [];

    /** @var list<ReturnSite> the responses thrown for the framework to send as they are */
    private array $carried = [];

    /** Throws whose status did not fold, and the notices they publish. */
    private UnreadStatuses $unreadStatuses;

    /** Calls the descend scope kept this build out of, and the notices they publish. */
    private SkippedDescents $skippedDescents;

    /** The catches a callee writes around where it runs a closure it was handed. */
    private readonly CalleeCatches $calleeCatches;

    /** What `throw_if()` and `throw_unless()` throw, off the argument they are handed. */
    private readonly HandedException $handedException;

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        // Descend scope: how far this build may WALK, which is what `project_paths` bounds.
        private readonly ProjectFilter $projectFilter,
        // Application scope: whether a file is the application's OWN, which is a different question —
        // a modular PSR-4 root is the application's and is never descended into. It is the only question
        // an actionability or dependency-recording read here asks; nothing walks by it.
        private readonly ProjectFilter $appFilter,
        // Declared scope: the descend scope before the host narrowed it. Nothing walks by it — it is
        // {@see SkippedDescents}' yardstick for which declined hops the reader can undo.
        private readonly ProjectFilter $declaredFilter,
        private readonly FileAnalyzer $fileAnalyzer,
        private readonly KnownThrowers $knownThrowers,
        private readonly CalleeResolver $calleeResolver,
        private readonly SubclassStatus $httpExceptionStatus,
        private readonly FactoryStatus $factoryStatus,
        private readonly CaseStatus $caseStatus,
        // A diagnostic leaves here publishable, like every other one the engine composes: the file a
        // notice names is a raw analyser path, and an engine is a contract another host can call.
        private readonly MessagePaths $labels,
        // No default: the budget is `EngineConfig::$throwDepth` and nowhere else. A second copy here
        // was dead — the one construction always passes the config's — and it read as the real one, so
        // changing it moved nothing while looking like it had.
        private readonly int $maxDepth,
        // How a returned expression is read as the response it is, so a carried one is read the same way.
        /** @var Closure(Node\Expr, Scope): list<array{type: DType, component: ComponentDeclaration|null}> */
        private readonly Closure $responseShapes,
        private readonly CarriedResponses $carriedResponses,
    ) {
        $this->unreadStatuses = new UnreadStatuses;
        $this->skippedDescents = new SkippedDescents($this->declaredFilter);
        $this->calleeCatches = new CalleeCatches($this->reflectionProvider, $this->calleeResolver, $this->appFilter);
        $this->handedException = new HandedException($this->reflectionProvider);
    }

    /**
     * What a method, closure or arrow function throws.
     *
     * @return list<ThrownException>
     */
    public function analyze(CallableBody $body, string $selfLabel): array
    {
        $this->begin();

        if ($body->declaration instanceof Node\Expr\ArrowFunction) {
            $body = CallableBody::ofArrow($body->declaration, $this->fileAnalyzer->stableScope($body->returns[0]['scope']));
        }

        return $this->deduped($this->bodyPoints($body, $selfLabel, 0, [], [], [], false));
    }

    /**
     * A body's throws: a method's or closure's off its throw points ({@see analyzeMethod()}), an arrow
     * function's off its one expression ({@see arrowPoints()}).
     *
     * @param  list<string>  $visited
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @param  bool  $asserted  whether the path into the body already passed a failed type test ({@see Assertions})
     * @return list<ThrownException>
     */
    private function bodyPoints(CallableBody $body, string $selfLabel, int $depth, array $visited, array $priorChain, array $caught, bool $asserted): array
    {
        return $body->declaration instanceof Node\Expr\ArrowFunction
            ? $this->arrowPoints($body->declaration, $body->returns[0]['scope'], $selfLabel, $depth, $visited, $priorChain, $caught, $asserted)
            : $this->analyzeMethod($body->declaration, $selfLabel, $depth, $visited, $priorChain, $caught, $asserted);
    }

    private function begin(): void
    {
        $this->visitedFiles = [];
        $this->carried = [];
        $this->unreadStatuses = new UnreadStatuses;
        $this->skippedDescents = new SkippedDescents($this->declaredFilter);
    }

    /**
     * The exceptions a RETURNED expression builds, each at the status a `throw` of that same expression would
     * state — how a callable that answers with an exception for the framework to render (an exception map's
     * translation) is read. One grammar for a construction whether it is thrown or handed back: the status
     * read is {@see statusForType()} over the expression wrapped as the `throw` it stands for, so a local
     * assigned once, a static factory on the class and a pinned status all read here as they read at a throw.
     *
     * An `HttpResponseException` — or a subclass — is the response it carries ({@see carriesResponse()}), so it
     * answers with that response beside the class; the status its class reads as stands for a response the
     * adapter cannot read.
     *
     * Only classes a handler could be handed count: an instantiable `Throwable`. A return typed as an
     * interface or an abstract base names no class the response could be read from, and answers nothing.
     * Accumulates across calls, like {@see analyze()} within one body, so {@see diagnostics()} and
     * {@see visitedFiles()} cover every return read.
     *
     * @return list<ThrownException>
     */
    public function returned(Node\Expr $expr, Scope $scope, string $selfLabel): array
    {
        $frame = $this->frame($selfLabel, $scope, $expr);
        $thrown = new Node\Expr\Throw_($expr, $expr->getAttributes());

        $results = [];
        foreach ($scope->getType($expr)->getObjectClassNames() as $class) {
            if (! $this->reflectionProvider->hasClass($class)) {
                continue;
            }

            $reflection = $this->reflectionProvider->getClass($class);
            if ($reflection->isInterface() || $reflection->isAbstract() || ! $reflection->implementsInterface('Throwable')) {
                continue;
            }

            $statuses = $this->statusForType($reflection->getName(), null, $thrown, $scope, $frame)['statuses'];

            // One that carries a response is sent as that response, read as a `throw` of it would be.
            $before = count($this->carried);
            $responses = $this->carriesResponse($reflection->getName(), $thrown, $scope, $frame) ? array_slice($this->carried, $before) : [null];
            foreach ($statuses as $status) {
                foreach ($responses as $response) {
                    $results[] = new ThrownException($reflection->getName(), $status, [$frame], ThrowConfidence::Certain, ThrowDisposition::Signal, $response, self::builds($expr));
                }
            }
        }

        return $results;
    }

    /**
     * The responses {@see analyze()} found thrown for the framework to send as they are, each read as a return
     * written at its `throw`. Laravel renders an `HttpResponseException` by sending the response it carries,
     * and `abort()` handed a response throws one, so the server answers with that response's status and body.
     *
     * @return list<ReturnSite>
     */
    public function carriedResponses(): array
    {
        return $this->carried;
    }

    /**
     * @return list<string>
     */
    public function visitedFiles(): array
    {
        return array_keys($this->visitedFiles);
    }

    /**
     * The notices this analysis has to give — a status it could not read
     * ({@see UnreadStatuses::diagnostics()}), and a body the descend scope kept it out of
     * ({@see SkippedDescents::diagnostics()}). They ride the analysis, so a warm build reports what a
     * cold one did.
     *
     * @return list<Diagnostic>
     */
    public function diagnostics(): array
    {
        return [
            ...$this->unreadStatuses->diagnostics($this->labels),
            ...$this->skippedDescents->diagnostics($this->labels),
        ];
    }

    /**
     * `$caught` is every class a `catch` on the path here names — the catches around each call descended
     * through, and around each closure's call — since what this body raises reaches those catches first.
     * `$asserted` is the same for the guards on the path: a body reached only past a failed type test raises
     * nothing a request reaches with its own type tests passed ({@see Assertions}).
     *
     * @param  list<string>  $visited
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @return list<ThrownException>
     */
    private function analyzeMethod(
        MethodReturnStatementsNode|FunctionReturnStatementsNode|ClosureReturnStatementsNode $methodNode,
        string $selfLabel,
        int $depth,
        array $visited,
        array $priorChain,
        array $caught,
        bool $asserted,
    ): array {
        $results = [];
        /** @var array<string, Type> $pointed what each node with a throw point of its own throws, by start and end offset */
        $pointed = [];

        foreach ($methodNode->getStatementResult()->getThrowPoints() as $throwPoint) {
            $node = $throwPoint->getNode();
            $type = $throwPoint->getType();

            // A call whose every declared class a catch took names nothing that escapes it, and a declaring
            // callee is never descended for what it might throw besides. Its closure arguments still run:
            // they are read below with the calls a catch left no point for at all.
            if ($type instanceof NeverType) {
                continue;
            }

            $pointed[self::key($node)] = $type;

            $scope = $this->fileAnalyzer->stableScope($throwPoint->getScope());
            $frame = $this->frame($selfLabel, $scope, $node);
            $caughtHere = [...$caught, ...$this->catchesAround($methodNode, $node, $scope)];
            $behind = $asserted || Assertions::behind($methodNode, $node);

            // Layer 3': a closure handed to the callee. Ahead of the layers, because the callee's own
            // answer says nothing about what the closure it runs throws.
            foreach ($this->applyClosures($node, $scope, $selfLabel, $depth, $visited, $priorChain, $frame, $caughtHere, $behind) as $result) {
                $results[] = $result;
            }

            foreach ($this->applyLayers($node, $scope, $type, $throwPoint->isExplicit(), $depth, $visited, $priorChain, $frame, $caughtHere, $behind) as $result) {
                $results[] = $result;
            }
        }

        // Layer 3' again, for a call or `throw` inside a `try` that has no point of its own to carry it.
        $scope = $this->fileAnalyzer->stableScope($methodNode->getStatementResult()->getScope());
        foreach (EnclosingCatches::guarded($methodNode) as $site) {
            if (isset($pointed[self::key($site)])) {
                continue;
            }

            $frame = $this->frame($selfLabel, $scope, $site);
            $caughtHere = [...$caught, ...$this->catchesAround($methodNode, $site, $scope)];
            $behind = $asserted || Assertions::behind($methodNode, $site);
            foreach ($this->applyClosures($site, $scope, $selfLabel, $depth, $visited, $priorChain, $frame, $caughtHere, $behind) as $result) {
                $results[] = $result;
            }

            // A catch took every class the analyser could name here and then rethrows, so what was raised
            // still leaves. Where the rethrow names a class the analyser narrowed its variable to, its own
            // point says so; where it names none, the site is read as the point it makes outside the try.
            $point = $this->owedToRethrow($methodNode, $site, $pointed, $scope) ? $this->pointOutsideTry($site, $scope) : null;
            if ($point !== null) {
                [$type, $explicit] = $point;
                foreach ($this->applyLayers($site, $scope, $type, $explicit, $depth, $visited, $priorChain, $frame, $caughtHere, $behind) as $result) {
                    $results[] = $result;
                }
            }
        }

        return $results;
    }

    /**
     * Whether a catch around the node lets out what it caught by something that names no class of its own —
     * a `throw` with no point or a bare `Throwable` one, or a hand-off to a callee that may rethrow it.
     *
     * @param  array<string, Type>  $pointed
     */
    private function owedToRethrow(MethodReturnStatementsNode|FunctionReturnStatementsNode|ClosureReturnStatementsNode $body, Node $node, array $pointed, Scope $scope): bool
    {
        foreach (EnclosingCatches::rethrowsAround($body, $node, $this->keeps($scope)) as $rethrow) {
            if (! $rethrow instanceof Node\Expr\Throw_) {
                return true;
            }

            $type = $pointed[self::key($rethrow)] ?? null;
            if ($type === null || $this->isBareThrowable($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the callee a catch hands its exception to provably keeps it: an application method or function
     * whose body reads the parameter only through {@see EnclosingCatches::ACCESSORS}, by
     * {@see EnclosingCatches::readsWhole()} — the grammar the catch's own hand-off is read with. Anything this
     * build cannot read lets it out. The callee's files decide the answer either way, so they are dependencies
     * whenever it resolves.
     *
     * @return Closure(Node\Expr\CallLike, int): bool
     */
    private function keeps(Scope $scope): Closure
    {
        return function (Node\Expr\CallLike $call, int $position) use ($scope): bool {
            $callee = $this->calleeResolver->resolve($call, $scope);
            if ($callee === null || ! $this->projectFilter->isProjectFile($callee->file)) {
                return false;
            }

            $this->dependOn([$callee->file, $callee->writtenIn()]);
            $body = $this->fileAnalyzer->callee($callee);
            $argument = $call->getArgs()[$position] ?? null;
            if ($body === null || $argument === null) {
                return false;
            }

            $reflection = $body instanceof FunctionReturnStatementsNode ? $body->getFunctionReflection() : $body->getMethodReflection();
            $bound = null;
            foreach (($reflection->getVariants()[0] ?? null)?->getParameters() ?? [] as $index => $parameter) {
                if ($argument->name === null ? $index === $position : $parameter->getName() === $argument->name->toString()) {
                    $bound = $parameter;
                }
            }

            return $bound !== null && ! $bound->isVariadic() && $bound->passedByReference()->no()
                && ! EnclosingCatches::readsWhole($body->getStatements(), $bound->getName());
        };
    }

    /** Start and end offset: a chained call starts where the call it is chained on does. */
    private static function key(Node $node): string
    {
        return $node->getStartFilePos().':'.$node->getEndFilePos();
    }

    /**
     * The type and explicitness of the point a `throw` or a call makes where no catch is around it: what the
     * thrown expression is, or what the reached callee declares — a bare `Throwable` where it declares
     * nothing. Null for a call that does not resolve.
     *
     * @return array{Type, bool}|null
     */
    private function pointOutsideTry(Node\Expr\CallLike|Node\Expr\Throw_ $node, Scope $scope): ?array
    {
        if ($node instanceof Node\Expr\Throw_) {
            return [$scope->getType($node->expr), true];
        }

        $reached = $this->calleeResolver->reached($node, $scope);
        if ($reached === null) {
            return null;
        }
        $declared = $reached->getThrowType();

        return [$declared ?? new ObjectType(Throwable::class), $declared !== null];
    }

    /**
     * Layers 2, 1 and 3, in that order, for one call or `throw`.
     *
     * @param  list<string>  $visited
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @return list<ThrownException>
     */
    private function applyLayers(
        Node $node,
        Scope $scope,
        Type $type,
        bool $explicit,
        int $depth,
        array $visited,
        array $priorChain,
        Frame $frame,
        array $caught,
        bool $asserted,
    ): array {
        // A point an operand always throws ahead of is never reached: what leaves is that operand's own
        // throw, read at its own point. The enum whose cases say so is a dependency either way.
        if (Unreached::byOperand($node, $scope, fn (string $enum) => $this->dependOn(DeclarationFiles::of($enum)))) {
            return [];
        }

        $calleeName = $this->calleeResolver->name($node);
        $callee = $this->calleeResolver->resolve($node, $scope);

        // A call read off a `@method` tag naming a real method carries the magic method's throws, and
        // PHP runs the real one ({@see CalleeResolver::shadowedMethod()}), so the point is re-read as
        // what the analyser would have made of that method: its `@throws`, or an undeclared call.
        $shadowed = $this->calleeResolver->shadowedMethod($node, $scope);
        if ($shadowed !== null) {
            $declared = $shadowed->getThrowType();
            if ($declared !== null && $declared->isVoid()->yes()) {
                return [];
            }
            $explicit = $declared !== null;
            $type = $declared ?? new ObjectType(Throwable::class);
        } elseif ($explicit && $node instanceof Node\Expr\CallLike && $this->isBareThrowable($type)) {
            // A callee that never returns and declares nothing gets an explicit bare `Throwable` from the
            // analyser, which names nothing: it is the undeclared call it would be typed `void`, and is
            // read as one, as {@see pointOutsideTry()} reads it. A declared `@throws` stays authoritative.
            $explicit = $this->calleeResolver->reached($node, $scope)?->getThrowType() !== null;
        }

        // `throw_if()` and `throw_unless()` throw what they are handed, read as the `throw` written for it.
        $handed = $this->handedThrows($node, $scope, $callee);
        if ($handed !== null) {
            // The helper throws only where its condition says so, which is a guard like any other on the path.
            $guarded = $asserted || $this->handedAsserts($node, $scope);
            $results = [];
            foreach ($handed as [$throw, $throwScope, $thrownType]) {
                foreach ($this->applyExplicit(null, $throw, $throwScope, $thrownType, $priorChain, $frame, $caught, [], $guarded) as $result) {
                    $results[] = $result;
                }
            }

            return $results;
        }

        // `from()` on a backed enum handed a constant throws only what that value can. The enum's cases
        // decide it, so its files are dependencies even where nothing is left to publish. Handed a value the
        // application stored, it fails only where the application's own guarantee did.
        $certain = [];
        $reached = $explicit ? $this->calleeResolver->reached($node, $scope) : null;
        $lookup = $explicit ? EnumLookup::of($node, $scope, $reached) : null;
        $asserted = $asserted || ($explicit && EnumLookup::readsStored($node, $scope, $reached));
        if ($lookup !== null) {
            [$enum, $outcomes] = $lookup;
            $this->dependOn(DeclarationFiles::of($enum));

            $kept = array_values(array_filter($type->getObjectClassNames(), static fn (string $class): bool => isset($outcomes[$class])));
            if ($kept === []) {
                return [];
            }

            $type = TypeCombinator::union(...array_map(static fn (string $class): Type => new ObjectType($class), $kept));
            $certain = array_keys(array_filter($outcomes));
        }

        // Layer 2: KnownThrowers registry, keyed on the callee name — for callees we cannot read.
        $registryResults = $this->applyRegistry($calleeName, $callee, $node, $scope, $type, $explicit, $priorChain, $frame, $caught);
        if ($registryResults !== null) {
            return $registryResults;
        }

        // Layer 1: explicit concrete type (literal throw, @throws, stub).
        if ($explicit && ! $this->isBareThrowable($type)) {
            return $this->applyExplicit($callee, $node, $scope, $type, $priorChain, $frame, $caught, $certain, $asserted);
        }

        // Layer 3: implicit bare Throwable — descend, or drop it as noise.
        return $explicit ? [] : ($this->applyDescent($callee, $depth, $visited, $priorChain, $frame, $caught, $asserted) ?? []);
    }

    /**
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @return list<ThrownException>|null null where the registry has no say, empty where a catch took its answer
     */
    private function applyRegistry(
        ?string $calleeName,
        ?Callee $callee,
        Node $node,
        Scope $scope,
        Type $type,
        bool $explicit,
        array $priorChain,
        Frame $frame,
        array $caught,
    ): ?array {
        if ($calleeName === null) {
            return null;
        }

        $thrower = $this->knownThrowers->forFunction($calleeName);
        // A function thrower either folds its status from an argument (`abort($status)`) or carries a
        // fixed one — never assume arg 0 (`abort_if` puts it at arg 1).
        [$statuses, $isExact] = $thrower !== null && $thrower->foldsStatusFromArgument()
            ? $this->abortStatuses($node, $scope, $thrower->statusArgIndex)
            : [null, false];
        $thrower ??= $this->knownThrowers->forMethod($calleeName);

        if ($thrower === null || $this->readsCalleeBody($callee)) {
            return null;
        }

        if ($this->neverThrows($node, $scope)) {
            return [];
        }

        // `abort()` handed a response rather than a status throws an `HttpResponseException` carrying it.
        $response = $thrower->foldsStatusFromArgument() ? $this->handedResponse($node, $scope, $thrower->statusArgIndex) : null;
        if ($response !== null) {
            if (! $this->isCaught(self::HTTP_RESPONSE_EXCEPTION, $caught)) {
                $this->carry($response, $scope, $frame);
            }

            return [];
        }

        // Certain when PHPStan corroborated the same concrete type; likely when we rescued a bare-Throwable.
        $corroborated = $explicit && in_array($thrower->exceptionFqcn, $type->getObjectClassNames(), true);

        $results = [];
        foreach ($statuses ?? [$thrower->fixedStatus] as $status) {
            $thrown = $isExact ? $thrower->thrownAt($status) : $thrower->exceptionFqcn;
            if ($this->isCaught($thrown, $caught)) {
                continue;
            }

            // The registry answers null for one entry shape only — one that folds its status from an argument
            // ({@see KnownThrower}'s two constructors leave a fixed-status entry nothing to fail at) — so that
            // fold is the reason, and the file the fold READ is what says whether anyone can act on it — the
            // exception here is always the framework's own, so the class says nothing about who can.
            $read = $status ?? $this->unread(
                $thrower->exceptionFqcn,
                UnreadStatusReason::DynamicArgument,
                $frame->location,
                $this->appFilter->isProjectFile($scope->getFile()),
            );

            $results[] = new ThrownException(
                $thrown,
                $read,
                [...$priorChain, $frame],
                $corroborated ? ThrowConfidence::Certain : ThrowConfidence::Likely,
                ThrowDisposition::Signal,
                isExactClass: $isExact,
            );
        }

        return $results;
    }

    /**
     * Every status an `abort()` is handed: each code the argument is written as (`$gone ? 404 : 403`, `'404'`,
     * which PHP takes as the number), or the one it folds to, null where that is unread. Beside them, whether the
     * code itself says so: the status decides the class thrown, and a docblock's word is not enough for that.
     *
     * @return array{non-empty-list<int|null>, bool}
     */
    private function abortStatuses(Node $node, Scope $scope, ?int $argIndex): array
    {
        $folded = $this->foldStatusArg($node, $scope, $argIndex);
        $argument = $argIndex !== null && $node instanceof Node\Expr\CallLike && ! $node->isFirstClassCallable()
            ? ArgumentSlots::of($node->getArgs())->at($argIndex)
            : null;
        // Which case a read is of is decided at run time, or by the call a helper is reached by.
        if ($argument === null || $this->caseStatus->disagrees($argument, $scope)) {
            return [[$folded], false];
        }

        $statuses = [];
        $written = $scope->getNativeType($argument);
        foreach ($written->isConstantScalarValue()->yes() ? $written->getConstantScalarValues() : [] as $code) {
            $code = is_string($code) && ctype_digit($code) ? (int) $code : $code;
            $code = is_int($code) ? HttpStatusCode::folded($code) : null;
            if ($code === null) {
                return [[$folded], false];
            }
            $statuses[$code] = $code;
        }
        ksort($statuses);

        return $statuses === []
            ? [[$folded], $folded !== null && CaseStatus::isWritten($argument, $scope)]
            : [array_values($statuses), true];
    }

    /**
     * Records an unread status and answers the "no status" every caller in the status path hands back
     * for one — which is what makes the invariant hold of the ANALYSIS and not just of a type: the only
     * expression in this class that produces a null status is this call, so a status the document
     * publishes as unplaced is one the build has something to say about. A null status is what the
     * adapter keys at its own unplaced status, so the condition that PUBLISHES such a response and the
     * condition the build can REPORT on are one fact rather than two readers agreeing.
     *
     * It takes the record's PARTS rather than the record, so filing is the only way to build one at all
     * and "recorded but dropped" is not a thing this class can express. Where the records then go, and
     * which of them are worth a reader's time, is {@see UnreadStatuses}.
     *
     * Whether the report reaches anyone is a separate question, answered later and off the file the fold
     * read ({@see UnreadStatus::isActionable()}). Silence there is a decision about the audience;
     * silence here would be a fact nobody recorded.
     */
    private function unread(string $fqcn, UnreadStatusReason $reason, SourceLocation $at, bool $inProject): null
    {
        return $this->unreadStatuses->record(new UnreadStatus($fqcn, $reason, $at, $inProject));
    }

    /**
     * Whether this build can read the callee's own body — the invariant that keeps layer 2 honest.
     *
     * The registry is keyed on a BARE METHOD NAME, so it may only ever speak for code we cannot read:
     * a framework method behind vendor, a trait's method (which resolves to the USING class's file and
     * isn't declared there), a magic forward, a stub. Where the callee IS a project method whose body
     * this build analyses, layers 1 and 3 read what it actually throws, and a name-keyed guess must
     * never overrule that: an application's own `validate()` throwing its own exception is that
     * exception, not a 422 `ValidationException`.
     *
     * The predicate is deliberately the same one descent uses ({@see applyDescent}) — a project file
     * whose harvest really holds the method — so nothing that layer 3 would have dropped silently
     * loses the registry's rescue. It is asked only after an entry matched, so a build pays for the
     * file analysis only where a call shares a framework method's name.
     */
    private function readsCalleeBody(?Callee $callee): bool
    {
        return $callee !== null
            && $this->projectFilter->isProjectFile($callee->file)
            && $this->fileAnalyzer->callee($callee) !== null;
    }

    /**
     * The throws a call to Laravel's `throw_if()` or `throw_unless()` makes, each the `throw` of what it is
     * handed ({@see HandedException}): none where its condition never throws, and null for any other call or
     * one whose argument cannot be read, which its `@throws` then answers for. Gated on the callee as the
     * registry is ({@see readsCalleeBody()}): an application's own `throw_if()` is read as its body says.
     *
     * @return list<array{Node\Expr\Throw_, Scope, Type}>|null
     */
    private function handedThrows(Node $node, Scope $scope, ?Callee $callee): ?array
    {
        if (! $node instanceof Node\Expr\FuncCall
            || $callee === null
            || ! HandedException::handles($callee->method)
            || $this->readsCalleeBody($callee)
        ) {
            return null;
        }

        $function = $this->calleeResolver->reached($node, $scope);
        if (! $function instanceof FunctionReflection) {
            return null;
        }

        if (GuardCondition::neverThrows($function, $node, $scope)) {
            return [];
        }

        return $this->handedException->of($node, $function, $scope, $this->closureArgument(...));
    }

    /** Whether a call is one of Laravel's conditional throwers handed a condition it never throws on. */
    private function neverThrows(Node $node, Scope $scope): bool
    {
        $function = $node instanceof Node\Expr\FuncCall ? $this->calleeResolver->reached($node, $scope) : null;

        return $function instanceof FunctionReflection && GuardCondition::neverThrows($function, $node, $scope);
    }

    /** Whether a `throw_if()` or `throw_unless()` throws only where the condition it is handed fails a type test. */
    private function handedAsserts(Node $node, Scope $scope): bool
    {
        if (! $node instanceof Node\Expr\FuncCall) {
            return false;
        }

        $function = $this->calleeResolver->reached($node, $scope);

        return $function instanceof FunctionReflection && Assertions::handed($function, $node);
    }

    /**
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @param  list<string>  $certain  classes a call is known to throw, not only declared to
     * @return list<ThrownException>
     */
    private function applyExplicit(
        ?Callee $callee,
        Node $node,
        Scope $scope,
        Type $type,
        array $priorChain,
        Frame $frame,
        array $caught,
        array $certain,
        bool $asserted,
    ): array {
        // php-parser v5 models `throw` only as an expression.
        $isLiteral = $node instanceof Node\Expr\Throw_;

        // A declared exception documents intent only from the APPLICATION's own code; a package's `@throws`
        // is plumbing. The application's whole source, not the descend scope: a guard in a modular PSR-4
        // root is the application saying what it raises as plainly as one in `app/`, and reading a
        // `@throws` is not walking into a body — how far descent may go is a separate question with
        // `project_paths` as its knob.
        $calleeIsApplication = ! $isLiteral && $callee !== null
            && $this->appFilter->isProjectFile($callee->file);

        // The `@throws` this point is reading is WRITTEN in the callee — a trait's guard clause, a service
        // method — so that file decides which exception the route publishes and joins the dependency set.
        // Descent records its callee for the same reason; an explicit point never reaches descent.
        if ($calleeIsApplication) {
            $this->dependOn([$callee->file, $callee->writtenIn()]);
        }

        $results = [];
        foreach ($this->concreteClasses($type) as $class) {
            if ($this->isCaught($class, $caught)) {
                continue;
            }

            if ($this->carriesResponse($class, $node, $scope, $frame)) {
                continue;
            }

            // A callee raising one class at several statuses is several responses ({@see ThrowSiteStatus}).
            $resolution = $this->statusForType($class, $callee, $node, $scope, $frame);
            $fellBack = $resolution['fellBack'];
            foreach ($resolution['statuses'] as $status) {
                $results[] = new ThrownException(
                    $class,
                    $status,
                    [...$priorChain, $frame],
                    $isLiteral || in_array($class, $certain, true) ? ThrowConfidence::Certain : ThrowConfidence::Declared,
                    ThrowSignal::disposition($isLiteral, $calleeIsApplication, $fellBack, $fellBack && ($asserted || $this->signalsDefect($class))),
                    isExactClass: $node instanceof Node\Expr\Throw_ && self::builds($node->expr),
                );
            }
        }

        return $results;
    }

    /**
     * @param  list<string>  $visited
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @return list<ThrownException>|null null when there is nothing to descend into
     */
    private function applyDescent(
        ?Callee $callee,
        int $depth,
        array $visited,
        array $priorChain,
        Frame $frame,
        array $caught,
        bool $asserted,
    ): ?array {
        // Depth first, and that ORDER is the notice's actionability below: a hop the budget would have
        // stopped at anyway is not one widening the scope recovers, so it must not be reported as one.
        if ($callee === null || $depth >= $this->maxDepth) {
            return null;
        }

        // The file gate, not depth, does the real containment: vendor is a terminal, never descended.
        if (! $this->projectFilter->isProjectFile($callee->file)) {
            // The point this declined is a bare `Throwable` PHPStan flagged and nothing else read, so
            // the drop is a response the document will not carry. Whether that is worth saying is
            // {@see SkippedDescents::record()}'s question: it keeps only the hops the HOST's own
            // narrowing closed, which are the ones the reader can open again.
            $this->skippedDescents->record(new SkippedDescent(
                $callee->class,
                $callee->method,
                $callee->file,
                $frame->location,
            ));

            return null;
        }

        $key = $callee->key();
        if (in_array($key, $visited, true)) {
            return []; // cycle guard — treated as descended (no drop)
        }

        // Both files: the harvest comes off the declaring class's, and a trait's body is written in another.
        $this->dependOn([$callee->file, $callee->writtenIn()]);
        $childNode = $this->fileAnalyzer->callee($callee);
        if ($childNode === null) {
            return [];
        }

        return $this->analyzeMethod(
            $childNode,
            $callee->label(),
            $depth + 1,
            [...$visited, $key],
            [...$priorChain, $frame],
            $caught,
            $asserted,
        );
    }

    /**
     * The throws of a closure the analysed body hands to the call at this throw point.
     *
     * PHPStan scopes a closure separately, so a `throw` inside one reaches the enclosing method as the
     * CALL that was given the closure — a bare `Throwable` where the callee declares one and nothing at
     * all where it does not. The closure's own body is where the exception and its status are written, and
     * {@see FileAnalyzer::closures()} already holds it against the same walk — or, for an arrow function,
     * {@see FileAnalyzer::arrows()}, read by {@see arrowPoints()}.
     *
     * One hop and no further, and no interprocedural analysis: the closure has to be one this body itself
     * writes, either at the argument or one assignment behind it. Depth is descent's own, so a closure
     * counts against the same budget a callee does and a callee reached from inside one is bounded by what
     * the closure spent. There is no vendor gate, because there is no new file to gate: the closure is
     * written in the body the analysis is already reading, and refusing it would drop a real error from a
     * route whose action a package happens to ship.
     *
     * @param  list<string>  $visited
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @return list<ThrownException>
     */
    private function applyClosures(
        Node $node,
        Scope $scope,
        string $selfLabel,
        int $depth,
        array $visited,
        array $priorChain,
        Frame $frame,
        array $caught,
        bool $asserted,
    ): array {
        if ($depth >= $this->maxDepth
            || ! $node instanceof Node\Expr\CallLike
            || $node->isFirstClassCallable()
        ) {
            return [];
        }

        $results = [];
        foreach ($node->getArgs() as $position => $argument) {
            $closure = $this->closureArgument($argument->value, $scope);
            if ($closure === null) {
                continue;
            }

            $this->dependOn([$scope->getFile()]);

            // The closure runs where the callee calls it, so the catches around each of those places are on
            // its path too; what escapes any one of them escapes. Where they cannot all be named, only the
            // caller's catches apply.
            $inCallee = $this->calleeCatches->around($node, $position, $scope);
            if ($inCallee['file'] !== null) {
                $this->dependOn([$inCallee['file']]);
            }

            // `$visited` travels through untouched: a closure is not a callee anyone can cycle back into,
            // and the depth it spends is what bounds it. What it must not do is lose the callees the path
            // has already descended into, which is what that list is.
            foreach ($inCallee['sites'] ?? [[]] as $site) {
                $read = $this->bodyPoints($closure, $selfLabel.'::{closure}', $depth + 1, $visited, [...$priorChain, $frame], [...$caught, ...$site], $asserted);
                foreach ($read as $result) {
                    $results[] = $result;
                }
            }
        }

        return $results;
    }

    /**
     * The harvested closure or arrow function one argument is — written at the call, or held in a local
     * behind it — an arrow with the scope inside it.
     */
    private function closureArgument(Node\Expr $expr, Scope $scope): ?CallableBody
    {
        [$written] = $this->localValue($expr, $scope);

        if ($written instanceof Node\Expr\ArrowFunction) {
            $arrow = $this->fileAnalyzer->arrows($scope->getFile())[$written->getStartFilePos()] ?? null;

            return $arrow === null ? null : CallableBody::ofArrow($arrow[0], $this->fileAnalyzer->stableScope($arrow[1]));
        }

        $closure = $written instanceof Node\Expr\Closure ? ($this->fileAnalyzer->closures($scope->getFile())[$written->getStartFilePos()] ?? null) : null;

        return $closure === null ? null : CallableBody::ofClosure($closure);
    }

    /**
     * An arrow function's throws. The analyser hangs an arrow function's throw points on no node of its
     * own, and its body can hold no `try`, so each call and `throw` in its one expression is read as the
     * point it makes where no catch is around it ({@see pointOutsideTry()}) — the grammar a body's guarded
     * calls are read with — and then through the layers, and the closures, a body's points go through.
     *
     * @param  list<string>  $visited
     * @param  list<Frame>  $priorChain
     * @param  list<string>  $caught
     * @return list<ThrownException>
     */
    private function arrowPoints(
        Node\Expr\ArrowFunction $arrow,
        Scope $scope,
        string $selfLabel,
        int $depth,
        array $visited,
        array $priorChain,
        array $caught,
        bool $asserted,
    ): array {
        $results = [];
        foreach (EnclosingCatches::pointsIn([$arrow->expr]) as $node) {
            $frame = $this->frame($selfLabel, $scope, $node);
            $behind = $asserted || Assertions::behindIn([$arrow->expr], $node);
            foreach ($this->applyClosures($node, $scope, $selfLabel, $depth, $visited, $priorChain, $frame, $caught, $behind) as $result) {
                $results[] = $result;
            }

            $point = $this->pointOutsideTry($node, $scope);
            if ($point !== null) {
                foreach ($this->applyLayers($node, $scope, $point[0], $point[1], $depth, $visited, $priorChain, $frame, $caught, $behind) as $result) {
                    $results[] = $result;
                }
            }
        }

        return $results;
    }

    /**
     * The classes the catches around one throw point name, resolved where they are written
     * ({@see EnclosingCatches}).
     *
     * @return list<string>
     */
    private function catchesAround(MethodReturnStatementsNode|FunctionReturnStatementsNode|ClosureReturnStatementsNode $body, Node $node, Scope $scope): array
    {
        return array_map(
            static fn (Node\Name $name): string => $scope->resolveName($name),
            EnclosingCatches::of($body, $node, $this->keeps($scope)),
        );
    }

    /**
     * Whether a catch on the path takes every instance of `$fqcn` — PHP's own rule, an instance of a class
     * the catch names. A class either side of the test this build cannot reflect takes nothing, so an
     * exception it cannot place is kept rather than dropped: a catch NARROWER than the thrown class takes
     * only some of its instances, and the rest still leave.
     *
     * The answer is written in every class either side's ancestry is, kept or dropped alike, so those files
     * join the dependency set: re-parenting the thrown class changes what the route publishes.
     *
     * @param  list<string>  $caught
     */
    private function isCaught(string $fqcn, array $caught): bool
    {
        if ($caught === [] || ! $this->reflectionProvider->hasClass($fqcn)) {
            return false;
        }

        $thrown = $this->reflectionProvider->getClass($fqcn);
        $this->dependOn($this->ancestryFiles($thrown));

        $taken = false;
        foreach ($caught as $class) {
            if (! $this->reflectionProvider->hasClass($class)) {
                continue;
            }

            $catch = $this->reflectionProvider->getClass($class);
            $this->dependOn($this->ancestryFiles($catch));
            $taken = $taken || $thrown->is($catch->getName());
        }

        return $taken;
    }

    /**
     * Whether a class is one PHP defines as a defect in the program — `LogicException` and its family, which
     * "should lead directly to a fix in your code" — so no request reaches it in an application without one.
     * The class's ancestry decides it, so those files join the dependency set.
     */
    private function signalsDefect(string $fqcn): bool
    {
        if (! $this->reflectionProvider->hasClass($fqcn)) {
            return false;
        }

        $class = $this->reflectionProvider->getClass($fqcn);
        $this->dependOn($this->ancestryFiles($class));

        return $class->is(LogicException::class);
    }

    /**
     * The files a class, its parents and its interfaces are declared in — everything `is()` reads. A
     * built-in class has no file of its own, only a stub the analyser may reach by more than one path.
     *
     * @return list<string>
     */
    private function ancestryFiles(ClassReflection $class): array
    {
        $files = [];
        foreach ([$class, ...$class->getParents(), ...array_values($class->getInterfaces())] as $each) {
            $file = $each->isBuiltin() ? null : $each->getFileName();
            if ($file !== null) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * One throw per identity, in status-then-class order — for {@see analyze()} and for throws gathered by
     * {@see returned()}. The one kept is the one the document hears most from ({@see ThrowDisposition::rank()}),
     * then the most confident: a class one site raises as an error and another as an assertion is an error.
     *
     * @param  list<ThrownException>  $raw
     * @return list<ThrownException>
     */
    public function deduped(array $raw): array
    {
        $byIdentity = [];
        foreach ($raw as $throw) {
            $key = $throw->identityKey();
            $kept = $byIdentity[$key] ?? null;
            if ($kept === null
                || [$throw->disposition->rank(), $throw->confidence->rank()] > [$kept->disposition->rank(), $kept->confidence->rank()]
            ) {
                $byIdentity[$key] = $throw;
            }
            // Of its class itself only where every site that throws it says so.
            if ($kept !== null && $kept->isExactClass !== $throw->isExactClass) {
                $byIdentity[$key] = $byIdentity[$key]->exactly(false);
            }
        }

        $list = array_values($byIdentity);
        usort($list, static function (ThrownException $a, ThrownException $b): int {
            return [$a->httpStatusHint ?? PHP_INT_MAX, $a->exceptionFqcn]
                <=> [$b->httpStatusHint ?? PHP_INT_MAX, $b->exceptionFqcn];
        });

        return $list;
    }

    /** Whether `$expr` is a `new` of a class it names, so no subclass can be what it makes. */
    private static function builds(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\New_ && $expr->class instanceof Node\Name && $expr->class->toLowerString() !== 'static';
    }

    private function frame(string $selfLabel, Scope $scope, Node $node): Frame
    {
        return new Frame($selfLabel, new SourceLocation($scope->getFile(), $node->getStartLine()));
    }

    /**
     * The status one call passes in `$argIndex`, folded in the scope AT the call.
     *
     * `$constructor` is the callee's signature where the caller knows it — a `throw new X(…)`, whose
     * constructor names its parameters and defaults the status slot. The registry path passes none: PHPStan
     * hands a function throw point the NORMALIZED call, so its named arguments already sit in the positions
     * the registry indexes, and `abort()` defaults no status to fall back on.
     *
     * `$read` is how the slot's argument becomes the status where the class reads it through the enum case
     * it holds ({@see SubclassStatus::statusRead()}); with none, the argument is the status itself.
     *
     * @param  array{names: list<string>, default: int|null}  $constructor
     */
    private function foldStatusArg(
        Node $node,
        Scope $scope,
        ?int $argIndex,
        array $constructor = ['names' => [], 'default' => null],
        ?ParamAccessor $read = null,
    ): ?int {
        if ($argIndex === null || ! $node instanceof Node\Expr\CallLike) {
            return null;
        }

        return ConstructionStatus::inSlot(
            $node,
            $argIndex,
            $constructor,
            function (Node\Expr $argument) use ($scope, $read): ?int {
                // A `throw new X(HttpStatus::CONFLICT)` takes its status from another file's declaration,
                // which then decides what this route publishes ({@see ConstantSource}) — as does the enum a
                // `throw new Refused(Reason::Gone)` reads its status off.
                $fold = $this->caseStatus->of($argument, $scope, $read);
                $this->dependOn([...ConstantSource::files($argument, $scope->getClassReflection()?->getName()), ...$fold['files']]);

                return $fold['status'];
            },
        );
    }

    /**
     * @param  list<string>  $files
     */
    private function dependOn(array $files): void
    {
        foreach ($files as $file) {
            $this->visitedFiles[$file] = true;
        }
    }

    /**
     * Concrete (non-`Throwable`/`Exception`) object class names on a type.
     *
     * @return list<string>
     */
    private function concreteClasses(Type $type): array
    {
        return array_values(array_filter(
            $type->getObjectClassNames(),
            static fn (string $name): bool => $name !== 'Throwable' && $name !== 'Exception',
        ));
    }

    private function isBareThrowable(Type $type): bool
    {
        return $this->concreteClasses($type) === [];
    }

    /**
     * The statuses a thrown type carries — one, unless the callee that declared it raises it at several —
     * and whether that answer is the FALLBACK rather than something the code states. The two are separate
     * because 500 is a real status a class may pin, and because "an HTTP error whose status did not fold" is
     * a third answer again — a null status, which is not the same claim as "no HTTP status at all".
     *
     * @return array{statuses: non-empty-list<int|null>, fellBack: bool}
     */
    private function statusForType(string $fqcn, ?Callee $callee, Node $node, Scope $scope, Frame $frame): array
    {
        // KnownThrowers is the single source: exact FQCN wins, else a subclass inherits its parent's status.
        $exact = $this->knownThrowers->statusForExceptionFqcn($fqcn);
        if ($exact !== null) {
            return ['statuses' => [$exact], 'fellBack' => false];
        }

        if ($this->reflectionProvider->hasClass($fqcn)) {
            $reflection = $this->reflectionProvider->getClass($fqcn);
            foreach ($this->knownThrowers->knownStatuses() as $known => $status) {
                if ($reflection->is($known)) {
                    return ['statuses' => [$status], 'fellBack' => false];
                }
            }
        }

        if ($this->httpExceptionStatus->governs($fqcn)) {
            // `fellBack` states the rule {@see ThrowSignal} is written to, which is "no status anyone could
            // read" — not "the answer was the 500". Being an HttpException subclass is not itself a status:
            // a vendor `@throws` of one this build cannot read says no more about the API than any other
            // vendor plumbing, and calling it read would promote it to a Signal with nothing behind it.
            $read = $this->httpStatus($fqcn, $callee, $node, $scope, $frame);

            return ['statuses' => $read, 'fellBack' => $read === [null]];
        }

        return ['statuses' => [500], 'fellBack' => true]; // internal / unhandled
    }

    /**
     * What an `HttpException` subclass's status is here: the one the class pins on every instance, else the
     * one THIS throw builds it with, else — where the throw is a call whose `@throws` is all this point
     * carries — the one the callee that declared it builds with ({@see inDeclaringCallee()}), and only then
     * the one every construction the class writes of itself agrees on ({@see SubclassStatus::agreed()}).
     * Where none of them reads, the answer is a recorded {@see UnreadStatus}, which is what
     * {@see diagnostics()} reports from. Only the declaring callee can answer with more than one status.
     *
     * The order is what keeps the last two honest, and it runs from the most specific reading to the least.
     * A site that DID present a construction has already said what this response is, and a
     * `throw new X($chosenAtRunTime)` that would not fold has said the class's agreement is not it. A
     * declaring callee is the next thing to have said something: what IT builds is what this call raises,
     * where the class's every construction is only what the class raises somewhere. So each answers only
     * where the reading above it could not speak.
     *
     * The reason each record carries is what happened at the SITE, while its actionability is the file the
     * fold that gave up was reading — the rule in docs/design/inference-embedding.md §6, which is also why
     * only the last branch here, where nothing but the class could speak, may answer `ForeignClass`.
     *
     * @return non-empty-list<int|null>
     */
    private function httpStatus(string $fqcn, ?Callee $callee, Node $node, Scope $scope, Frame $frame): array
    {
        // The class's own file now decides what this route publishes, so it joins the dependency set.
        $this->dependOn($this->httpExceptionStatus->filesFor($fqcn));

        $pinned = $this->httpExceptionStatus->pinned($fqcn);
        if ($pinned !== null) {
            return [$pinned];
        }

        $site = $this->atThrowSite($fqcn, $node, $scope);
        if ($site['status'] !== null) {
            return [$site['status']];
        }

        if ($site['foldedHere']) {
            return [$this->unread(
                $fqcn,
                UnreadStatusReason::DynamicConstruction,
                $frame->location,
                $this->appFilter->isProjectFile($scope->getFile()),
            )];
        }

        $spoke = $site['spoke'];
        if (! $spoke) {
            $declared = $this->inDeclaringCallee($fqcn, $callee);
            if ($declared['statuses'] !== []) {
                return $declared['statuses'];
            }

            // A fold in the callee's own body gave up, so that is the file the notice is judged against —
            // the same rule the site branch above reads, one hop along.
            if ($declared['read'] !== null) {
                return [$this->unread(
                    $fqcn,
                    UnreadStatusReason::DynamicConstruction,
                    $frame->location,
                    $this->appFilter->isProjectFile($declared['read']),
                )];
            }

            $spoke = $declared['spoke'];
        }

        if (! $spoke) {
            $agreement = $this->httpExceptionStatus->agreed($fqcn);
            $this->dependOn($agreement['files']);
            if ($agreement['status'] !== null) {
                return [$agreement['status']];
            }
        }

        // Nothing that could speak for this response did — the class forwards no slot to fold into, names a
        // factory this build may not read, or nothing anywhere on the path presented a construction — so the
        // fold that gave up was reading the CLASS's own declarations. Where those belong to a package, no
        // edit the reader owns would have made a number readable; the record is kept all the same, because
        // the document publishes the unplaced status either way.
        $ownClass = $this->declaredByApplication($fqcn);

        return [$this->unread(
            $fqcn,
            $ownClass
                ? ($spoke ? UnreadStatusReason::DynamicConstruction : UnreadStatusReason::UnstatedByClass)
                : UnreadStatusReason::ForeignClass,
            $frame->location,
            $ownClass,
        )];
    }

    /**
     * The status the callee that DECLARED this throw builds the exception with — the reading a `@throws`
     * used to stand in the way of.
     *
     * A `@throws` is authoritative about WHICH class a call raises, and layer 1 takes it and stops. It says
     * nothing about which STATUS, and the two are different claims: an application that documents its guards
     * — the idiomatic thing to do — has a `throw X::notFound()` two lines into the callee, and stopping at
     * the call turned every per-factory status into the placeholder 500 the class's disagreeing factories
     * fall back to. So the construction is read one hop on, off the same body descent would have walked into
     * had the docblock not been there.
     *
     * One hop and no further, and the same grammar the throw site reads: each `throw` of this class in the
     * callee is folded by {@see atThrowSite()} in its own scope, and what a SET of those readings states is
     * {@see ThrowSiteStatus}'s rule — which is where the three ways a set can fail to speak are written
     * down, and why the answer is a function of the set rather than of the order the walk met it in.
     *
     * Reading a body is not walking into it: what descent bounds is which errors the document CARRIES, and
     * this changes only what the error it already carries says. So the gate is the application's own source
     * ({@see SubclassStatus} for the whole argument, and the priming that makes it cost nothing), not
     * the descend scope — a modular guard states its status as plainly as one in `app/`.
     *
     * `read` is the file whose expression gave up, for the actionability rule, and null where the callee
     * only ever handed the question on.
     *
     * @return StatedRead
     */
    private function inDeclaringCallee(string $fqcn, ?Callee $callee): array
    {
        // No readings at all is how this says nothing — a literal `throw`, a package's declaration, a body
        // this build cannot open — so the reads after it still run.
        if ($callee === null || ! $this->appFilter->isProjectFile($callee->file)) {
            return ThrowSiteStatus::stated([]);
        }

        $body = $this->fileAnalyzer->callee($callee);
        if ($body === null) {
            return ThrowSiteStatus::stated([]);
        }

        // Both files, for the reason descent records both: a trait's guard clause is written in one file and
        // reported by PHP as the using class's.
        $this->dependOn([$callee->file, $callee->writtenIn()]);

        $readings = [];
        foreach ($this->writtenByCallee($callee, $body) as $throwPoint) {
            $node = $throwPoint->getNode();
            $scope = $this->fileAnalyzer->stableScope($throwPoint->getScope());

            // A `throw_if()` there is the `throw` of what it is handed, as it is at a call site.
            $calleeHere = $node instanceof Node\Expr\FuncCall ? $this->calleeResolver->resolve($node, $scope) : null;
            $sites = $this->handedThrows($node, $scope, $calleeHere) ?? [[$node, $scope, $throwPoint->getType()]];

            foreach ($sites as [$site, $siteScope, $type]) {
                if ($site instanceof Node\Expr\Throw_ && in_array($fqcn, $this->concreteClasses($type), true)) {
                    $readings[] = [...$this->atThrowSite($fqcn, $site, $siteScope), 'file' => $siteScope->getFile()];
                }
            }
        }

        return ThrowSiteStatus::stated($readings);
    }

    /**
     * The throw points of the code the declaring callee writes itself: its body, the closures written inside
     * it — a `transaction()` callback is still the callee's own guard, though the analyser hands its throws
     * to whoever calls it — and the private methods of its own class it calls, which no subclass can stand
     * in for. Read, not walked into: one hop, and nothing a helper calls in turn.
     *
     * @return list<ThrowPoint>
     */
    private function writtenByCallee(Callee $callee, MethodReturnStatementsNode|FunctionReturnStatementsNode $body): array
    {
        $points = array_values($body->getStatementResult()->getThrowPoints());
        $statements = $body->getStatements();
        $finder = new NodeFinder;

        $closures = $this->fileAnalyzer->closures($callee->writtenIn());
        foreach ($finder->findInstanceOf($statements, Node\Expr\Closure::class) as $closure) {
            $written = $closures[$closure->getStartFilePos()] ?? null;
            if ($written !== null) {
                $points = [...$points, ...array_values($written->getStatementResult()->getThrowPoints())];
            }
        }

        foreach ($callee->class === null ? [] : PrivateHelpers::called($callee->class, $statements) as $helper) {
            $written = $this->fileAnalyzer->method($callee->file, $callee->class, $helper);
            if ($written !== null) {
                $points = [...$points, ...array_values($written->getStatementResult()->getThrowPoints())];
            }
        }

        return $points;
    }

    /**
     * Whether the exception class itself is the application's, which is whose declarations were read —
     * and so whether anyone reading a notice about it owns the edit that would state a status. The
     * application's own scope, not the descend scope: a class in a modular PSR-4 root is one its author
     * can go and annotate, and this build reads it.
     */
    private function declaredByApplication(string $fqcn): bool
    {
        return $this->reflectionProvider->hasClass($fqcn)
            && $this->appFilter->isProjectFile($this->reflectionProvider->getClass($fqcn)->getFileName());
    }

    /**
     * The status a `throw` states for a class that pins none: the argument it writes into the slot the
     * class forwards, or — where it names a static factory instead — the one that factory builds with.
     * Read off the construction the throw names, which is the one written at it or one assignment behind
     * it ({@see localValue()}).
     *
     * `spoke` says whether the site PRESENTED a construction at all, which is a different fact from what
     * that construction folded to. A throw point that merely declares the exception, a rethrow of one
     * this body did not build, a throw built somewhere this hop is not entitled to read — none of them say
     * anything about how the exception was constructed, and only there may the class answer for itself. A
     * construction that presented itself and would not fold has spoken: it says the response is whatever
     * was chosen at run time, which the class's own agreement is no evidence for.
     *
     * `foldedHere` is the narrower fact, and why the two are not one flag: it says the expression this read
     * gave up on is written in the file the `throw` is. A construction into a class that forwards no status
     * slot presented itself and folded nothing HERE — there was no argument at this site to read at all.
     *
     * @return array{status: int|null, spoke: bool, foldedHere: bool}
     */
    private function atThrowSite(string $fqcn, Node $node, Scope $scope): array
    {
        if (! $node instanceof Node\Expr\Throw_) {
            return ['status' => null, 'spoke' => false, 'foldedHere' => false];
        }

        [$thrown, $scope] = $this->localValue($node->expr, $scope);

        $slot = $this->httpExceptionStatus->statusParameter($fqcn);
        $construction = $this->construction($thrown, $fqcn, $scope);
        if ($construction !== null) {
            return [
                'status' => $slot === null ? null : $this->foldStatusArg(
                    $construction,
                    $scope,
                    $slot,
                    $this->httpExceptionStatus->constructorSlot($fqcn, $slot),
                    $this->httpExceptionStatus->statusRead($fqcn),
                ),
                'spoke' => true,
                'foldedHere' => $slot !== null,
            ];
        }

        $factory = $this->factoryName($thrown, $fqcn, $scope);
        if ($factory === null) {
            return ['status' => null, 'spoke' => false, 'foldedHere' => false];
        }

        $read = $this->factoryStatus->forFactory($fqcn, $factory);
        // The factory's file decides what this route publishes too, so it joins the dependency set.
        $this->dependOn($read['files']);

        // The factory's body is read where this build is entitled to read it, so what gave up there is a
        // declaration of the class's rather than a line of this one.
        return ['status' => $read['status'], 'spoke' => true, 'foldedHere' => false];
    }

    /**
     * What an expression really names, with the scope that value is written in: the expression itself, or —
     * where it is a local — the one this body assigned to it exactly once. `$e = new X(451); … throw $e;`
     * builds its status one statement behind the throw, and a reader that only matched at the throw called
     * that site silent and let the class's own agreement answer over the top of a construction the code
     * really made; `$reject = function () { … }; $db->transaction($reject);` hands a body over one
     * assignment back the same way.
     *
     * A local written twice, bound by a `catch`, or taken from a parameter answers null from
     * {@see FileAnalyzer::localAssignments()}, and the variable stands — which is the rethrow that says
     * nothing about how the exception was built.
     *
     * The scope travels with the expression because a fold happens where the value is WRITTEN, for the
     * reason {@see FileAnalyzer::scopeAtCall()} states.
     *
     * @return array{Node\Expr, Scope}
     */
    private function localValue(Node\Expr $expr, Scope $scope): array
    {
        if (! $expr instanceof Node\Expr\Variable || ! is_string($expr->name)) {
            return [$expr, $scope];
        }

        $key = FileAnalyzer::scopeKey($scope);
        $assigned = $key === null
            ? null
            : ($this->fileAnalyzer->localAssignments($scope->getFile())[$key][$expr->name] ?? null);

        return $assigned === null ? [$expr, $scope] : $assigned;
    }

    /**
     * Whether this `throw` builds an `HttpResponseException` whose response can be read, which it then carries:
     * the framework's own class or an application's subclass, built at the throw or by a static factory on the
     * class ({@see CarriedResponses}).
     */
    private function carriesResponse(string $fqcn, Node $node, Scope $scope, Frame $frame): bool
    {
        if (! $node instanceof Node\Expr\Throw_ || ! $this->reflectionProvider->hasClass($fqcn)) {
            return false;
        }

        $class = $this->reflectionProvider->getClass($fqcn);
        if (! $class->is(self::HTTP_RESPONSE_EXCEPTION)) {
            return false;
        }

        // A subclass's constructors decide what it carries, so its whole hierarchy keys the route.
        if ($fqcn !== self::HTTP_RESPONSE_EXCEPTION) {
            $this->dependOn($this->ancestryFiles($class));
        }

        [$thrown, $scope] = $this->localValue($node->expr, $scope);
        $construction = $this->construction($thrown, $fqcn, $scope);
        if ($construction !== null) {
            $carried = $this->carriedResponses->constructed($construction, $fqcn, $scope);
            $responses = $carried === null ? [] : [$carried];
        } else {
            $factory = $this->factoryName($thrown, $fqcn, $scope);
            $read = $factory === null ? ['responses' => [], 'files' => []] : $this->carriedResponses->fromFactory($fqcn, $factory);
            $this->dependOn($read['files']);
            $responses = $read['responses'];
        }

        foreach ($responses as [$response, $at]) {
            $this->carry($response, $at, $frame);
        }

        return $responses !== [];
    }

    /**
     * The response an `abort()`-style call is handed where its status goes, or null where that argument
     * is a status. The call is the normalized one, as {@see foldStatusArg()} reads it.
     */
    private function handedResponse(Node $node, Scope $scope, ?int $argIndex): ?Node\Expr
    {
        if ($argIndex === null || ! $node instanceof Node\Expr\CallLike || $node->isFirstClassCallable()) {
            return null;
        }

        $argument = ArgumentSlots::of($node->getArgs())->at($argIndex);
        if ($argument === null) {
            return null;
        }

        $type = $scope->getType($argument);
        foreach (['Symfony\\Component\\HttpFoundation\\Response', 'Illuminate\\Contracts\\Support\\Responsable'] as $handed) {
            if ((new ObjectType($handed))->isSuperTypeOf($type)->yes()) {
                return $argument;
            }
        }

        return null;
    }

    /** Records the response a `throw` carries, read as a return written where the throw is. */
    private function carry(Node\Expr $response, Scope $scope, Frame $frame): void
    {
        foreach (($this->responseShapes)($response, $scope) as $shape) {
            $this->carried[] = new ReturnSite($shape['type'], $frame->location, $shape['component']);
        }
    }

    /** The `new X(...)` a thrown expression is, where X is the exception the status is wanted for. */
    private function construction(Node\Expr $expr, string $fqcn, Scope $scope): ?Node\Expr\New_
    {
        if (! $expr instanceof Node\Expr\New_ || ! $expr->class instanceof Node\Name) {
            return null;
        }

        return $scope->resolveName($expr->class) === $fqcn ? $expr : null;
    }

    /**
     * The static factory a thrown expression names ON the exception's own class — `throw X::conflicting()`.
     * A factory called on anything else builds through code this hop is not entitled to read as X's.
     */
    private function factoryName(Node\Expr $expr, string $fqcn, Scope $scope): ?string
    {
        if (! $expr instanceof Node\Expr\StaticCall
            || ! $expr->class instanceof Node\Name
            || ! $expr->name instanceof Node\Identifier
            || $scope->resolveName($expr->class) !== $fqcn
        ) {
            return null;
        }

        return $expr->name->toString();
    }
}
