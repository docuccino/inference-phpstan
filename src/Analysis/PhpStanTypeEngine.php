<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Analysis;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\CallableRef;
use Docuccino\Core\Inference\CallCondition;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\ComponentDeclaration;
use Docuccino\Core\Inference\ConditionTree;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\DType\VoidT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TraceReport;
use Docuccino\Core\Inference\TraceVisitor;
use Docuccino\Core\Inference\TypeCondition;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Provenance\RootRelativeSourcePathResolver;
use Docuccino\Core\Support\Fqcn;
use Docuccino\Inference\PhpStan\Metadata\ClassMetadataFactory;
use Docuccino\Inference\PhpStan\Runtime\FileWalks;
use Docuccino\Inference\PhpStan\Runtime\RuntimeAdapter;
use Docuccino\Inference\PhpStan\Support\ConstantFiles;
use Docuccino\Inference\PhpStan\Support\ProjectFilter;
use Docuccino\Inference\PhpStan\Support\SourceOrder;
use Docuccino\Inference\PhpStan\Support\WrappedModelFiles;
use Docuccino\Inference\PhpStan\Throwing\AnalyzedBodies;
use Docuccino\Inference\PhpStan\Throwing\CarriedResponses;
use Docuccino\Inference\PhpStan\Throwing\CaseStatus;
use Docuccino\Inference\PhpStan\Throwing\ClassBodies;
use Docuccino\Inference\PhpStan\Throwing\FactoryStatus;
use Docuccino\Inference\PhpStan\Throwing\ReturnedExceptions;
use Docuccino\Inference\PhpStan\Throwing\SubclassStatus;
use Docuccino\Inference\PhpStan\Throwing\ThrowAnalyzer;
use Docuccino\Inference\PhpStan\Throwing\Unreached;
use Docuccino\Inference\PhpStan\Trace\CalleeResolver;
use Docuccino\Inference\PhpStan\Trace\ReturnValueFolder;
use Docuccino\Inference\PhpStan\Trace\Tracer;
use Docuccino\Inference\PhpStan\Trace\TypeScopeImpl;
use Docuccino\Inference\PhpStan\Translation\TypeTranslator;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\InArrowFunctionNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use Throwable;

/**
 * The PHPStan/Larastan {@see TypeEngine}: harvests `MethodReturnStatementsNode` for per-return-path
 * types, runs the 3-layer {@see ThrowAnalyzer}, and drives the interprocedural {@see Tracer}. Every
 * method is total — a failure becomes `UnknownT` plus a warning diagnostic, never an exception.
 *
 * @phpstan-type Probes array{calls: list<Node\Expr\MethodCall>, tests: list<Node\Expr\Instanceof_>}
 * @phpstan-type NarrowedSite array{pos: int, line: int, type: DType, component: ComponentDeclaration|null, guard: list<list<string>>, delegates: bool, echoes: string|null, conditions: list<CallCondition>, typeConditions: list<TypeCondition>, reachedWhen: ConditionTree|null, scope: Scope|null, expr: Node\Expr|null, foldScope: Scope}
 *
 * @internal
 */
final class PhpStanTypeEngine implements TypeEngine
{
    /** The method name a closure route's action carries: it has no class, and is found by its line. */
    private const CLOSURE = '{closure}';

    /**
     * Per-build memo of action analyses, so one controller method is analysed once however many routes
     * reach it — and once for a whole export run rather than once per version document, since every
     * document asks the identical {@see ActionRef} sequence and the answer is a function of the ref alone.
     * Keyed on the ref's whole tuple and not on {@see ActionRef::symbol()}: see {@see actionKey()}.
     *
     * @var array<string, ActionAnalysis>
     */
    private array $actionMemo = [];

    /**
     * Per-build memo of callable analyses, so one handler body queried by many routes is analysed once.
     * It lives and dies with the engine instance — one container, one build, one memo.
     *
     * @var array<string, ActionAnalysis>
     */
    private array $callableMemo = [];

    /** Whether the callable being analysed answers a class otherwise than its subclasses. */
    private bool $exactnessMatters = false;

    /**
     * Built once per engine so its per-callee memo is reused across routes; lazily, so an engine that
     * never harvests a bare-response return never builds it.
     */
    private ?ResponseShapeRefiner $refiner = null;

    /** Reads the `#[ErrorComponent]` an analysed callable declares for the body it answers with. */
    private ?ComponentDeclarations $declarations = null;

    /**
     * Built once per engine, so an exception class thrown by forty routes is read once. Each answer is a
     * function of the class — or of the class and one factory name — alone, which is what makes the memo
     * sound across routes.
     */
    private ?SubclassStatus $httpExceptionStatus = null;

    private ?FactoryStatus $factoryStatus = null;

    /** Memoises each subclass's constructor walk the same way. */
    private ?CarriedResponses $carriedResponses = null;

    private ?ClassBodies $classBodies = null;

    private ?CaseStatus $caseStatus = null;

    private ?CalleeResolver $callees = null;

    private ?ConstantFiles $constantFiles = null;

    private ?WrappedModelFiles $wrappedModels = null;

    /**
     * The helpers a narrowed harvest is inside, outermost first: how deep it has followed the exception, and
     * which helper handing it back on would never end ({@see forwarded()}).
     *
     * @var list<string>
     */
    private array $forwarding = [];

    /**
     * The publishable form of a ref's label. Both {@see ActionRef::symbol()} and
     * {@see CallableRef::target()} fall back to the FILE where there is no class, and both say in so many
     * words that this makes them identity keys rather than something a diagnostic may print — so a
     * closure route named one absolutely in every message below until they came through here. No base
     * path has to be threaded in: the resolver's ladder finds the checkout from the file itself.
     *
     * The adapter relativises every action-analysis message again on the way into the document, which
     * is why nothing published ever carried the path — but the callable-side diagnostics cross no such
     * seam, and an engine is a contract another host can call, so the label leaves here publishable.
     * {@see ThrowAnalyzer} is handed the same relativiser for the same reason: the site an unread-status
     * notice names comes straight off the analyser, so it crosses here rather than incidentally later.
     */
    private readonly MessagePaths $labels;

    public function __construct(
        private readonly RuntimeAdapter $adapter,
        private readonly EngineConfig $config,
        private readonly TypeTranslator $translator,
        private readonly FileAnalyzer $fileAnalyzer,
        private readonly ProjectFilter $projectFilter,
        private readonly ClassMetadataFactory $classMetadataFactory,
        private readonly ProjectFilter $appFilter,
        // The descend scope the host would have used with nothing configured: not a scope anything
        // walks by, only the one that says which declined hops are the host's narrowing to undo.
        private readonly ProjectFilter $declaredFilter,
        private readonly FileWalks $walks,
    ) {
        $this->labels = new MessagePaths(new RootRelativeSourcePathResolver(''));
    }

    /** A ref's label, relativised — {@see $labels}. Never the memo key, which stays the raw identity. */
    private function label(ActionRef|CallableRef $ref): string
    {
        return $this->labels->relative(($ref instanceof CallableRef ? $ref->exactly(false) : $ref)->symbol());
    }

    public function analyzeAction(ActionRef $action): ActionAnalysis
    {
        return $this->actionMemo[self::actionKey($action)] ??= $this->analyzeActionUncached($action);
    }

    /**
     * The whole ref, and not {@see ActionRef::symbol()}, because symbol() is a LABEL and not an identity:
     * a closure route carries no class, so every closure in one routes file collapses onto
     * `routes/api.php::{closure}` there. What the answer can depend on is the file, the declaring class and
     * the method — {@see FileAnalyzer::method()} reads exactly those — plus the line, which is not there
     * merely to be reported: {@see traceClosure()} SELECTS which closure it walks by the line its
     * keyword is written on, so two refs differing only in line name two different bodies
     * and get two different answers. Two refs equal on all four are indistinguishable to this engine,
     * which is what lets one answer serve both.
     */
    private static function actionKey(ActionRef $action): string
    {
        return $action->file."\0".($action->class ?? '')."\0".$action->method."\0".$action->line;
    }

    private function analyzeActionUncached(ActionRef $action): ActionAnalysis
    {
        try {
            return $this->doAnalyze($action);
        } catch (Throwable $e) {
            return new ActionAnalysis(
                returns: [new ReturnSite(
                    new UnknownT('analysis failed: '.$e->getMessage()),
                    new SourceLocation($action->file, $action->line),
                )],
                throws: [],
                diagnostics: [new Diagnostic(
                    Severity::Warning,
                    'inference.action-failed',
                    sprintf('Type analysis of %s failed: %s', $this->label($action), $e->getMessage()),
                )],
                dependencyFiles: [$action->file],
            );
        } finally {
            // Drain so a mid-analysis throw can't leak the refiner's touched files or its truncation
            // count into the next analysis. No-op on the success path, which already drained.
            $this->drainRefinerFiles();
            $this->refiner?->takeTruncations();
        }
    }

    private function doAnalyze(ActionRef $action): ActionAnalysis
    {
        $body = $this->actionBody($action);

        if ($body === null) {
            return new ActionAnalysis(
                returns: [],
                throws: [],
                diagnostics: [$this->bodyNotFound($action)],
                dependencyFiles: [$action->file],
            );
        }

        $harvest = $this->harvestReturns($body, $action->file);
        $returns = $harvest['returns'];

        $throwAnalyzer = $this->makeThrowAnalyzer();
        $throws = $throwAnalyzer->analyze($body, $this->selfLabel($action));
        // A response thrown for the framework to send as it is answers the request as a returned one does.
        $returns = [...$returns, ...$throwAnalyzer->carriedResponses()];

        $truncation = $this->refinerTruncation($this->label($action));
        $diagnostics = $throwAnalyzer->diagnostics();

        return new ActionAnalysis(
            returns: $returns,
            throws: $throws,
            diagnostics: $truncation === null ? $diagnostics : [...$diagnostics, $truncation],
            dependencyFiles: $this->constantFiles()->with([$action->file, ...$harvest['files'], ...$throwAnalyzer->visitedFiles(), ...$this->drainRefinerFiles(), ...$this->wrappedModels()->of($action->class)]),
        );
    }

    /**
     * The body an action names: a method by its class and name, or a closure route's closure — full or
     * arrow, the two spellings PHP gives one thing — by the line reflection places it on.
     */
    private function actionBody(ActionRef $action): ?CallableBody
    {
        if ($action->class === null && $action->method === self::CLOSURE) {
            return $this->fileAnalyzer->callableAtLine($action->file, $action->line);
        }

        $node = $this->fileAnalyzer->method($action->file, $action->class, $action->method);

        return $node === null ? null : CallableBody::ofMethod($node);
    }

    /** Why an action has no body, naming the one cause the author can act on: two closures sharing a line. */
    private function bodyNotFound(ActionRef $action): Diagnostic
    {
        $closure = $action->class === null && $action->method === self::CLOSURE;

        return new Diagnostic(
            Severity::Warning,
            'inference.method-not-found',
            match (true) {
                ! $closure => sprintf('No analysable method body for %s.', $this->label($action)),
                $this->fileAnalyzer->closuresDeclaredOn($action->file, $action->line) > 1 => sprintf(
                    'No analysable body for %s: line %d declares more than one closure, and the line is all reflection gives to tell them apart.',
                    $this->label($action),
                    $action->line,
                ),
                default => sprintf('No analysable closure body for %s at line %d.', $this->label($action), $action->line),
            },
        );
    }

    /**
     * Every return a body can answer with, the arrow function's one implicit return included — but not one
     * whose value always throws before it is returned ({@see Unreached}), with the files of the enums that
     * decided so.
     *
     * @return array{returns: list<ReturnSite>, files: list<string>}
     */
    private function harvestReturns(CallableBody $body, string $file): array
    {
        $returns = [];
        $files = [];
        $read = static function (string $enum) use (&$files): void {
            $files = [...$files, ...DeclarationFiles::of($enum)];
        };
        foreach ($body->returns as $return) {
            $location = new SourceLocation($file, $return['at']->getStartLine());
            foreach ($this->answers($return['expr'], $this->fileAnalyzer->stableScope($return['scope']), $file) as [$expr, $scope]) {
                if ($expr !== null && Unreached::alwaysThrows($expr, $scope, $read)) {
                    continue;
                }
                // One return statement can be several responses: an application's `toResponse()` answering a
                // guard arm beside the framework's rendering ({@see ResponseShapeRefiner::refineArms()}).
                foreach ($this->siteShapes($expr, $scope) as $shape) {
                    $returns[] = new ReturnSite($shape['type'], $location, $shape['component']);
                }
            }
        }

        return ['returns' => $returns, 'files' => $files];
    }

    /**
     * A returned `match` or ternary as what each arm answers, where one of them is a response: the type all arms
     * share says neither the status nor the body of any. Between other values it stays the one value it is.
     *
     * @return list<array{Node\Expr|null, Scope}>
     */
    private function answers(?Node\Expr $expr, Scope $scope, string $file): array
    {
        $arms = $expr === null ? [] : $this->arms($expr, $scope, $file);
        foreach ($arms as [$arm, $armScope]) {
            foreach (count($arms) > 1 ? $armScope->getType($arm)->getObjectClassNames() : [] as $class) {
                if ($this->refiner()->responseRoot($class) !== null) {
                    // One that aborts answers with nothing.
                    return array_values(array_filter($arms, static fn (array $of): bool => ! $of[1]->getType($of[0]) instanceof NeverType));
                }
            }
        }

        return [[$expr, $scope]];
    }

    /**
     * {@see branches()}, through each arm of a `match` too.
     *
     * @return non-empty-list<array{Node\Expr, Scope}>
     */
    private function arms(Node\Expr $expr, Scope $scope, string $file): array
    {
        $arms = [];
        foreach ($expr instanceof Node\Expr\Match_ ? $expr->arms : [] as $arm) {
            array_push($arms, ...$this->arms($arm->body, $scope, $file));
        }
        if ($arms !== []) {
            return $arms;
        }

        $branches = $this->branches($expr, $scope, $file);
        if (count($branches) === 1) {
            return [[$expr, $scope]];
        }
        foreach ($branches as [$branch, $branchScope]) {
            array_push($arms, ...$this->arms($branch, $branchScope, $file));
        }

        return $arms === [] ? [[$expr, $scope]] : $arms;
    }

    /**
     * The first of {@see siteShapes()} — the one shape a narrowed renderer site can carry.
     *
     * @return array{type: DType, component: ComponentDeclaration|null}
     */
    private function siteShape(?Node\Expr $expr, Scope $scope): array
    {
        return $this->siteShapes($expr, $scope)[0];
    }

    /**
     * With {@see ResponseShapeRefiner} recovery for a generic-erased response. A refinement resolving to a
     * `return null`/void arm (framework delegation) yields {@see VoidT}; anything else is verbatim. The
     * component the recovery walked through is carried beside the type rather than inside it: it says
     * which method answered, not what the value is.
     *
     * @return non-empty-list<array{type: DType, component: ComponentDeclaration|null}>
     */
    private function siteShapes(?Node\Expr $expr, Scope $scope): array
    {
        if ($expr === null) {
            return [['type' => new VoidT, 'component' => null]];
        }

        $type = $this->translator->translate($scope->getType($expr));
        if (! $type instanceof ClassT) {
            return [['type' => $type, 'component' => null]];
        }
        if (ResponseShapeRefiner::isTransportFqcn($type->fqcn)) {
            // A file, stream or redirect: the status its call states, on the class it already is.
            return ResponseArms::sites($this->refiner()->refineArms($expr, $scope), $type, $type->fqcn);
        }
        if ($this->refiner()->isResponseSubclass($type->fqcn)) {
            // A response class the application derives: the status and body its constructor hands the
            // framework's, emitted as that framework class would be.
            return ResponseArms::sites($this->refiner()->refineArms($expr, $scope), $type, ResponseShapeRefiner::CANONICAL_RESPONSE);
        }
        if (! ResponseShapeRefiner::isResponseFqcn($type->fqcn)) {
            // The router sends a returned Responsable as its `toResponse()`, so an application-written one
            // answers for the object rather than the class's own shape.
            $rendered = $this->refiner()->renderedByOverride($expr, $scope) ?? [ReturnedWrap::sentAs($type, $expr, $scope, $this->refiner()->touchProject(...), $this->translator->translate(...))];

            return array_map(static fn (DType $each): array => ['type' => $each, 'component' => null], $rendered);
        }

        // Already rich (our extension typed `response()->json()`/`noContent()`) — authoritative, keep it,
        // unless the refiner reads the expression better than its resolved type does
        // ({@see ResponseShapeRefiner::outranksResolvedType()}): a `new JsonResponse(...)`, or a fluent
        // chain whose `->setStatusCode()` the erased generic carried straight past.
        if ($type->typeArgs !== [] && ! $this->refiner()->outranksResolvedType($expr, $scope)) {
            return [['type' => $type, 'component' => null]];
        }

        return ResponseArms::sites($this->refiner()->refineArms($expr, $scope), $type, ResponseShapeRefiner::CANONICAL_RESPONSE);
    }

    /** Every file an analysis answers with goes through here, so a value it read is keyed on where it was written. */
    private function constantFiles(): ConstantFiles
    {
        return $this->constantFiles ??= new ConstantFiles($this->adapter, $this->appFilter);
    }

    private function wrappedModels(): WrappedModelFiles
    {
        return $this->wrappedModels ??= new WrappedModelFiles($this->adapter->reflectionProvider(), $this->appFilter);
    }

    /**
     * @return list<string>
     */
    private function drainRefinerFiles(): array
    {
        return $this->refiner === null ? [] : $this->refiner->takeFiles();
    }

    /**
     * A response whose shape recovery ran out of descent depth or file budget is recovered as its bare
     * declared type — true, but poorer than the code says, so it is reported rather than degrading
     * quietly. Always drained, so a truncation can't be attributed to the next analysis.
     *
     * The sentence speaks of the RECOVERY and not of the finished response, because the engine cannot see
     * the document and `#[Response(type: …)]` answers the same node
     * (docs/design/defect-classes.md §"A diagnostic that asserts an outcome it never reads").
     */
    private function refinerTruncation(string $symbol): ?Diagnostic
    {
        $truncations = $this->refiner === null ? 0 : $this->refiner->takeTruncations();
        if ($truncations === 0) {
            return null;
        }

        return new Diagnostic(
            Severity::Info,
            'inference.response-shape-truncated',
            sprintf(
                'Response-shape recovery in %s stopped at its descent bound %d time(s); the shape recovered for the response is its bare declared type.',
                $symbol,
                $truncations,
            ),
            help: 'Flatten the chain between the `return` and the value it builds — every project-code call on the way is one hop, and the bound is not something config can raise. That is the only thing that clears this: stating the shape at a later layer corrects the document and leaves this notice naming the callable.',
        );
    }

    public function analyzeCallable(CallableRef $callable): ActionAnalysis
    {
        $known = $this->callableMemo[$callable->symbol()] ?? null;
        if ($known !== null) {
            return $known;
        }

        $this->exactnessMatters = false;
        $analysis = $this->analyzeCallableUncached($callable);
        if (! $this->exactnessMatters) {
            $this->callableMemo[$callable->exactly(! $callable->narrowsExactly)->symbol()] = $analysis;
        }

        return $this->callableMemo[$callable->symbol()] = $analysis;
    }

    /** @phpstan-impure */
    private function analyzeCallableUncached(CallableRef $callable): ActionAnalysis
    {
        try {
            return $this->doAnalyzeCallable($callable);
        } catch (Throwable $e) {
            return new ActionAnalysis(
                diagnostics: [new Diagnostic(
                    Severity::Warning,
                    'inference.callable-failed',
                    sprintf('Analysis of %s failed: %s', $this->label($callable), $e->getMessage()),
                )],
                dependencyFiles: [$callable->file],
            );
        } finally {
            // An analysis must not inherit a failed sibling's dependencies or its truncation count.
            $this->drainRefinerFiles();
            $this->refiner?->takeTruncations();
        }
    }

    private function doAnalyzeCallable(CallableRef $callable): ActionAnalysis
    {
        $method = $callable->method;
        if ($method === null) {
            $body = $this->fileAnalyzer->callableAtLine($callable->file, $callable->line);
        } else {
            $node = $this->fileAnalyzer->method($callable->file, $callable->class, $method);
            $body = $node === null ? null : CallableBody::ofMethod($node);
        }

        if ($body === null) {
            return new ActionAnalysis(
                diagnostics: [new Diagnostic(
                    Severity::Info,
                    'inference.callable-not-found',
                    sprintf('No analysable body for %s.', $this->label($callable)),
                )],
                dependencyFiles: [$callable->file],
            );
        }

        $narrowed = $this->harvestNarrowed($body, $callable);
        $returned = $callable->returnsExceptions
            ? $this->returnedExceptions($narrowed, $callable)
            : ['returns' => $narrowed['returns'], 'throws' => [], 'diagnostics' => [], 'files' => []];
        $truncation = $this->refinerTruncation($this->label($callable));

        // The analysed callable is the outermost hop on every path below it, so its own declaration wins
        // over any it descended through — and it is the only anchor a one-body renderer (an exception's
        // own `render()`) has. The file that method is WRITTEN in joins the deps whether or not it declares
        // anything, for the reason {@see ResponseShapeRefiner::declared()} states: an unoverridden method
        // belongs to the parent and a trait-imported one to the trait, neither of which `$callable->file`
        // names, and the absence of a name there is an answer too.
        $entry = $this->entryDeclaration($callable);
        $entryFile = $this->entryDeclarationFile($callable);

        return new ActionAnalysis(
            returns: $entry === null
                ? $returned['returns']
                : array_map(static fn (ReturnSite $site): ReturnSite => $site->withComponent($entry), $returned['returns']),
            throws: $returned['throws'],
            diagnostics: [...$narrowed['diagnostics'], ...$returned['diagnostics'], ...($truncation === null ? [] : [$truncation])],
            dependencyFiles: $this->constantFiles()->with([
                $callable->file,
                ...($entryFile === null ? [] : [$entryFile]),
                ...$narrowed['files'],
                ...$returned['files'],
                ...$this->drainRefinerFiles(),
                ...$this->wrappedModels()->of($callable->class),
            ]),
        );
    }

    /**
     * What a {@see CallableRef::$returnsExceptions} callable translates its parameter to, by
     * {@see ReturnedExceptions}' rule: each return read by the same grammar a `throw` of it would be
     * ({@see ThrowAnalyzer::returned()}).
     *
     * @param  array{returns: list<ReturnSite>, sites: list<NarrowedSite>}  $narrowed
     * @return array{returns: list<ReturnSite>, throws: list<ThrownException>, diagnostics: list<Diagnostic>, files: list<string>}
     */
    private function returnedExceptions(array $narrowed, CallableRef $callable): array
    {
        $analyzer = $this->makeThrowAnalyzer();
        $label = $this->label($callable);
        $sites = $narrowed['sites'];

        $read = ReturnedExceptions::of($narrowed['returns'], static function (int $index) use ($sites, $analyzer, $label): array {
            $expr = $sites[$index]['expr'] ?? null;

            return $expr === null ? [] : $analyzer->returned($expr, $sites[$index]['foldScope'], $label);
        });

        $throws = $analyzer->deduped($read['throws']);

        return ['returns' => $read['returns'], 'throws' => $throws, 'diagnostics' => $analyzer->diagnostics(), 'files' => $analyzer->visitedFiles()];
    }

    /** The `#[ErrorComponent]` the analysed callable itself declares; closures have nowhere to carry one. */
    private function entryDeclaration(CallableRef $callable): ?ComponentDeclaration
    {
        $class = $callable->class;
        $method = $callable->method;

        return $class === null || $method === null
            ? null
            : $this->declarations()->on($class, $method);
    }

    /** The file the analysed callable's method is written in, which is where a name for it can appear. */
    private function entryDeclarationFile(CallableRef $callable): ?string
    {
        $class = $callable->class;
        $method = $callable->method;

        return $class === null || $method === null
            ? null
            : $this->declarations()->fileFor($class, $method);
    }

    /**
     * Harvest a callable's return sites for a narrowing request. Each site pairs a recovered type with the
     * caught-variable class guard that makes it reachable — from PHPStan's per-return narrowing for an
     * `if ($e instanceof X) return …;` chain, or from the arm's own `instanceof` conditions for a
     * `match (true)` renderer (that outer `match` collapses to one return whose scope leaves `$e`
     * un-narrowed, so the arms have to be read off the AST). Source-order first match wins, matching the
     * runtime semantics of both shapes.
     *
     * Two honesty rules: a broad `return null` early-out (`if (! $request->expectsJson()) return null;`)
     * must not shadow a later per-type response arm, so a broad delegation site loses to any
     * response-producing one; and when a broad guard is chosen ahead of a later exact `instanceof` match,
     * or two arms match exactly, an info diagnostic says so rather than passing the shape off as certain.
     *
     * A ternary is the same conditional spelled inline, so it expands the way a `match` does — one site
     * per branch, each typed in the scope its condition leaves — rather than collapsing to the one type
     * both branches share, which for two responses is the supertype that says neither.
     *
     * With {@see CallableRef::$narrowToEvery} nothing is chosen: every site the narrowed type can reach
     * comes back, in source order, each carrying the parameter it returns unchanged and the literal
     * parameter calls and `instanceof` tests its scope proves ({@see ParameterUse}).
     *
     * A site handing the narrowed exception on to a project helper answers with what that helper answers
     * for it ({@see forwarded()}), so the narrowing reaches a `match` written inside the helper.
     *
     * `sites` are the harvested sites behind `returns`, for a reader that needs the expression itself, and
     * `files` the helpers' files those answers were read in.
     *
     * @return array{returns: list<ReturnSite>, diagnostics: list<Diagnostic>, sites: list<NarrowedSite>, files: list<string>}
     */
    private function harvestNarrowed(CallableBody $body, CallableRef $callable): array
    {
        $subject = self::narrowedSubject($callable);
        $narrowTo = $callable->narrowType;
        $every = $callable->narrowToEvery || $callable->returnsExceptions;
        $probes = $every
            ? ['calls' => ParameterUse::literalCalls($body->parameters, $body->nodes), 'tests' => ParameterUse::typeTests($body->parameters, $body->nodes)]
            : ['calls' => [], 'tests' => []];

        /** @var list<NarrowedSite> $sites */
        $sites = [];
        foreach ($body->returns as $return) {
            $expr = $return['expr'];
            $returnNode = $return['at'];
            $scope = $this->fileAnalyzer->stableScope($return['scope']);

            // One site per arm, so per-arm exception mapping composes with refinement — and, read for every
            // return, so each arm's answer is one of them even where no parameter is narrowed.
            $expands = $subject !== null || $every;
            if ($expands && $expr instanceof Node\Expr\Match_) {
                foreach ($this->matchArmSites($expr, $subject, $scope, $body, $probes, $callable, $every) as $armSite) {
                    $sites[] = $armSite;
                }

                continue;
            }

            if ($expands && $expr instanceof Node\Expr\Ternary && $expr->if !== null) {
                foreach ($this->branches($expr, $scope, $callable->file) as [$branch, $branchScope]) {
                    array_push($sites, ...$this->heldSites($branch, $branch, $branchScope, $subject, $body, $probes, $callable));
                }

                continue;
            }

            array_push($sites, ...$this->heldSites($expr, $returnNode, $scope, $subject, $body, $probes, $callable));
        }

        if ($subject === null || $narrowTo === null) {
            return ['returns' => $this->returnSites($sites, $callable), 'diagnostics' => [], 'sites' => $sites, 'files' => []];
        }

        $forwardedDiagnostics = [];
        $forwardedFiles = [];
        if (! $every && $subject instanceof Variable) {
            foreach ($sites as $index => $site) {
                $forwarded = $this->forwarded($site, $subject, $narrowTo, $body, $callable->narrowsExactly);
                if ($forwarded !== null) {
                    $sites[$index] = $forwarded['site'];
                    $forwardedDiagnostics = [...$forwardedDiagnostics, ...$forwarded['diagnostics']];
                    $forwardedFiles = [...$forwardedFiles, ...$forwarded['files']];
                }
            }
        }

        // Control-flow order, then every arm the narrowed type satisfies (empty guard = default branch).
        usort($sites, static fn (array $a, array $b): int => $a['pos'] <=> $b['pos']);
        $satisfiable = array_values(array_filter(
            $sites,
            fn (array $candidate): bool => NarrowingGuard::satisfiedBy($candidate['guard'], $narrowTo),
        ));

        if ($every) {
            // Reaching every site means asking each one, and PHPStan's own type for the parameter there is the
            // better answer where it has one: after `if ($e instanceof A) { return …; }` it says `$e` is
            // anything BUT an A, which no guard of required classes can spell. Where a guard joins its test
            // with another condition the scope proves neither, so the test is answered here, by the same reading.
            $admitted = [];
            foreach ($satisfiable as $candidate) {
                if (self::admits($candidate, $subject, $narrowTo)) {
                    $admitted[] = ['reachedWhen' => self::answerSubject($candidate['reachedWhen'], $subject, $narrowTo)] + $candidate;
                }
            }

            return ['returns' => $this->returnSites($admitted, $callable), 'diagnostics' => [], 'sites' => $admitted, 'files' => []];
        }

        $chosen = $this->chooseNarrowedSite($satisfiable, $narrowTo);

        return [
            'returns' => $this->returnSites($chosen === null ? [] : [$chosen], $callable),
            'diagnostics' => [...$forwardedDiagnostics, ...$this->narrowingAmbiguity($satisfiable, $chosen, $narrowTo, $callable)],
            'sites' => $chosen === null ? [] : [$chosen],
            'files' => $forwardedFiles,
        ];
    }

    /**
     * A site handing the narrowed exception on to a project helper — `return Problems::for($e);`, or
     * `->toResponse()` on what such a helper builds — answers with what that helper answers for the same
     * exception: its own return sites, harvested narrowed on the parameter the exception lands in and chosen
     * by the same rules. The site keeps its own position and guard, which decide whether it is reached at
     * all, and the helper's `#[ErrorComponent]` names the body over any below it, as a descended hop's does.
     *
     * Null, and the site stands as it was read, where it hands nothing on — the exception rebound first, or
     * passed anywhere but whole to one parameter — where the helper is not the application's, where the walk
     * is past its depth or back inside a helper it is already in, or where the helper reaches nothing for the
     * type.
     *
     * @param  NarrowedSite  $site
     * @return array{site: NarrowedSite, diagnostics: list<Diagnostic>, files: list<string>}|null
     */
    private function forwarded(array $site, Variable $subject, string $narrowTo, CallableBody $body, bool $isExact): ?array
    {
        $expr = $site['expr'];
        $scope = $site['foldScope'];
        $name = $subject->name;
        if ($expr === null || ! is_string($name) || ParameterUse::heldAt($expr, [$name], $body->nodes) === []) {
            return null;
        }

        $call = ForwardedSite::call($expr, fn (Node\Expr $receiver): bool => $this->rendersOwnResponse($receiver, $scope));
        $callee = $call === null ? null : ($this->callees ??= new CalleeResolver($this->adapter->reflectionProvider()))->resolve($call, $scope);
        if ($call === null
            || $callee === null
            || ! $this->appFilter->isProjectFile($callee->file)
            || in_array($callee->key(), $this->forwarding, true)
            || count($this->forwarding) >= $this->config->traceDepth
        ) {
            return null;
        }

        $parameter = HeldArguments::receiving(HeldArguments::parameters($callee->parameters($this->adapter->reflectionProvider())), $call->getArgs(), $name);
        $node = $parameter === null ? null : $this->fileAnalyzer->callee($callee);
        if ($parameter === null || $node === null) {
            return null;
        }
        $calleeBody = $node instanceof MethodReturnStatementsNode ? CallableBody::ofMethod($node) : CallableBody::ofFunction($node);

        $this->forwarding[] = $callee->key();
        try {
            $inner = $this->harvestNarrowed($calleeBody, new CallableRef($callee->file, $callee->class, $callee->method, narrowParameter: $parameter, narrowType: $narrowTo, narrowsExactly: $isExact));
        } finally {
            array_pop($this->forwarding);
        }

        $chosen = $inner['sites'][0] ?? null;
        if ($chosen === null) {
            return null;
        }

        $files = [$callee->file, $callee->writtenIn(), ...$inner['files']];
        $declared = null;
        if ($callee->class !== null) {
            $files[] = $this->declarations()->fileFor($callee->class, $callee->method) ?? $callee->file;
            $declared = $this->declarations()->on($callee->class, $callee->method);
        }

        return ['site' => ForwardedSite::answeredBy($site, $chosen, $declared), 'diagnostics' => $inner['diagnostics'], 'files' => $files];
    }

    /** Whether the one class an object is has a `toResponse()` the application wrote. */
    private function rendersOwnResponse(Node\Expr $object, Scope $scope): bool
    {
        $classes = $scope->getType($object)->getObjectClassNames();
        $provider = $this->adapter->reflectionProvider();

        return count($classes) === 1
            && $provider->hasClass($classes[0])
            && ResponsableRendering::of($provider->getClass($classes[0])->getNativeReflection(), ResponsableRendering::TO_RESPONSE, $this->appFilter->isProjectFile(...)) === ResponsableRendering::APPLICATION;
    }

    /**
     * @param  list<NarrowedSite>  $sites
     * @return list<ReturnSite>
     */
    private function returnSites(array $sites, CallableRef $callable): array
    {
        return array_map(
            static fn (array $s): ReturnSite => new ReturnSite($s['type'], new SourceLocation($callable->file, $s['line']), $s['component'], $s['echoes'], $s['conditions'], $s['typeConditions'], $s['reachedWhen']),
            $sites,
        );
    }

    /**
     * One returned expression as the branches it can take: a ternary's two, each in the scope its
     * condition leaves ({@see FileAnalyzer::branchScopes()}) and followed down through nested ternaries;
     * anything else, itself. The short `?:` form is not expanded — its true branch is the condition, whose
     * value this cannot type apart.
     *
     * @return list<array{Node\Expr, Scope}>
     */
    private function branches(Node\Expr $expr, Scope $scope, string $file): array
    {
        if (! $expr instanceof Node\Expr\Ternary || $expr->if === null) {
            return [[$expr, $scope]];
        }

        // A branch the walk never reached has no scope of its own, and filtering is the closest answer left.
        [$truthy, $falsey] = $this->fileAnalyzer->branchScopes($file, $expr)
            ?? [$scope->filterByTruthyValue($expr->cond), $scope->filterByFalseyValue($expr->cond)];

        return [
            ...$this->branches($expr->if, $truthy, $file),
            ...$this->branches($expr->else, $falsey, $file),
        ];
    }

    /**
     * `$guard` with each test of the narrowed parameter answered for a value of `$narrowTo`: true where every
     * such value passes, false where none can, and left for the host where a subclass may go either way.
     */
    private static function answerSubject(?ConditionTree $guard, Node\Expr $subject, string $narrowTo): ?ConditionTree
    {
        if ($guard === null || ! $subject instanceof Variable) {
            return $guard;
        }

        $answered = $guard->answered(static function (CallCondition|TypeCondition $leaf) use ($subject, $narrowTo): ?bool {
            if (! $leaf instanceof TypeCondition || $leaf->parameter !== $subject->name) {
                return null;
            }

            $passes = (new ObjectType($leaf->class))->isSuperTypeOf(new ObjectType($narrowTo));

            return $passes->maybe() ? null : $passes->yes();
        });

        return $answered->constrains() ? $answered : null;
    }

    /**
     * The guard the narrowed subject's type states in `$scope` ({@see NarrowingGuard::ofType()}); none
     * where nothing is narrowed.
     *
     * @return list<list<string>>
     */
    private function paramGuard(?Node\Expr $subject, Scope $scope): array
    {
        return $subject === null ? [] : NarrowingGuard::ofType($this->translator->translate($scope->getType($subject)));
    }

    /** What a narrowing request narrows: `$this->{property}` where it names one, else the parameter. */
    private static function narrowedSubject(CallableRef $callable): ?Node\Expr
    {
        if ($callable->narrowProperty !== null) {
            return new Node\Expr\PropertyFetch(new Variable('this'), $callable->narrowProperty);
        }

        return $callable->narrowParameter === null ? null : new Variable($callable->narrowParameter);
    }

    /** Whether `$expr` is the narrowed subject as source spells it. */
    private static function isSubject(Node\Expr $expr, Node\Expr $subject): bool
    {
        if ($subject instanceof Variable) {
            return $expr instanceof Variable && $expr->name === $subject->name;
        }

        return $subject instanceof Node\Expr\PropertyFetch
            && $expr instanceof Node\Expr\PropertyFetch
            && $expr->var instanceof Variable && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier && $subject->name instanceof Node\Identifier
            && $expr->name->toString() === $subject->name->toString();
    }

    /**
     * A parameter bound to another value before `$positioned` is reached narrows nothing there: what the
     * scope, or an arm's test of it, says is about the value bound since, so the site is open to every type.
     *
     * `$scope` has not narrowed the parameter at a `match` arm, so there only the guard says which types reach
     * it, and the arm is read for the class asked about. Its conditions may prove more, which the guard does
     * not check: `$e->getStatusCode() === 404` beside the class test, for one.
     *
     * @param  list<list<string>>|null  $guard  null for the guard `$subject`'s type in `$scope` states
     * @param  Probes  $probes
     * @param  string|null  $armFor  the class a `match` arm is read for
     * @param  bool|null  $rebound  whether it is bound to another value, where the caller has asked already
     * @return NarrowedSite
     */
    private function site(?Node\Expr $expr, Node $positioned, Scope $scope, ?Node\Expr $subject, ?array $guard, CallableBody $body, array $probes, bool $every, ?string $armFor = null, ?bool $rebound = null): array
    {
        $rebound ??= self::rebound($positioned, $subject, $body);
        $read = $scope;
        if ($armFor !== null && $subject !== null && ! $rebound) {
            $narrowed = $scope->filterByTruthyValue(new Node\Expr\Instanceof_($subject, new Node\Name\FullyQualified($armFor)));
            $read = $narrowed->getType($subject)->isSuperTypeOf(new ObjectType($armFor))->yes() ? $narrowed : $scope;
        }
        $shape = $this->siteShape($expr, $read);
        $param = $subject instanceof Variable && is_string($subject->name) ? $subject->name : null;
        $held = $every || $param !== null
            ? ParameterUse::heldAt($positioned, array_values(array_unique([...$body->parameters, ...($param === null ? [] : [$param])])), $body->nodes)
            : [];

        return [
            'pos' => SourceOrder::of($positioned),
            'line' => $positioned->getStartLine(),
            'type' => $shape['type'],
            'component' => $shape['component'],
            'guard' => $rebound ? [] : ($guard ?? $this->paramGuard($subject, $scope)),
            'delegates' => $this->isDelegation($shape['type']),
            'echoes' => $every ? $this->echoed($expr, $scope, $body) : null,
            'conditions' => ParameterUse::conditionsAt($scope, $probes['calls'], $held),
            'typeConditions' => ParameterUse::typeConditionsAt($scope, $probes['tests'], $held),
            'reachedWhen' => $every ? ParameterUse::reachedWhen($positioned, $scope, $body->parameters, $body->nodes) : null,
            'scope' => $rebound ? null : $scope,
            'expr' => $expr,
            'foldScope' => $scope,
        ];
    }

    /**
     * The site of one returned expression, or — for a variable assigned on some paths and not others — one per
     * value it may hold there ({@see HeldValues}), each read where it was assigned, with the guards that choose it.
     * A reader choosing one site is given one only where the narrowed type leaves a single value: which of
     * several is sent is not its to pick.
     *
     * @param  Probes  $probes
     * @return non-empty-list<NarrowedSite>
     */
    private function heldSites(?Node\Expr $expr, Node $positioned, Scope $scope, ?Node\Expr $subject, CallableBody $body, array $probes, CallableRef $callable): array
    {
        $every = $callable->narrowToEvery || $callable->returnsExceptions;
        $whole = $this->site($expr, $positioned, $scope, $subject, null, $body, $probes, $every);
        // Any other value may be written to by reference, or narrowed, between the two: it is what it is here.
        $held = $expr instanceof Variable && ! $callable->returnsExceptions && $this->isResponse($whole['type']) ? HeldValues::at($expr, $body->nodes) : null;
        if (! $expr instanceof Variable || ! is_string($expr->name) || $held === null) {
            return [$whole];
        }

        $sites = [];
        foreach ($held as $path) {
            $along = static fn (string $name): bool => ParameterUse::untouchedAlong($path['ran'], $positioned, $name, $body->nodes);
            if ($path['value'] === null || $path['at'] === null) {
                if (! in_array($expr->name, $body->parameters, true)) {
                    continue; // never assigned on this path, so nothing is sent on it
                }
                // Its type here is joined with every other path's, and says nothing of the value handed in.
                $site = ['type' => new UnknownT('a parameter written to'), 'component' => null, 'expr' => null, 'echoes' => $every && $along($expr->name) ? $expr->name : null] + $whole;
                $at = $scope;
            } else {
                $at = $this->fileAnalyzer->scopeAtAssignment($callable->file, $path['at']);
                if ($path['branch'] !== null) {
                    $at = $this->fileAnalyzer->branchScopes($callable->file, $path['branch'][0])[$path['branch'][1] ? 0 : 1] ?? null;
                }
                if ($at === null) {
                    return [$whole];
                }
                $site = $this->site($path['value'], $path['value'], $at, $subject, null, $body, $probes, $every);
                // One of several responses.
                if (! $site['type'] instanceof ClassT || ! $this->isResponse($site['type'])) {
                    return [$whole];
                }
                if ($site['echoes'] !== null && ! ($along($site['echoes']) && $along($expr->name))) {
                    $site['echoes'] = null;
                }
                $fqcn = $site['type']->fqcn;
                $sent = $this->refiner()->restatedAlong($path['value'], $at, $expr, $path['ran']);
                if ($sent !== null) {
                    $sentAs = ResponseShapeRefiner::isTransportFqcn($fqcn) ? $fqcn : ResponseShapeRefiner::CANONICAL_RESPONSE;
                    $site = ['expr' => null] + ResponseArms::sites($sent[0] === null ? null : [$sent[0]], new ClassT($fqcn), $sentAs)[0] + $site;
                }
                $site = ['pos' => $whole['pos'], 'line' => $whole['line']] + $site;
            }

            $guards = [...ParameterUse::guardsTo($positioned, $body->nodes), ...$path['when']];
            $sites[] = ['reachedWhen' => ParameterUse::requiring($guards, $at, $body->parameters, $body->nodes)] + $site;
        }

        if (! $every) {
            $narrowTo = $callable->narrowType;
            $sites = $subject === null || $narrowTo === null ? $sites : array_values(array_filter($sites, static fn (array $site): bool => NarrowingGuard::satisfiedBy($site['guard'], $narrowTo) && self::admits($site, $subject, $narrowTo)));

            return count($sites) === 1 ? $sites : [$whole];
        }

        return $sites === [] ? [$whole] : $sites;
    }

    /**
     * Whether a value of `$narrowTo` can reach the site, by its guards and by PHPStan's own type for the parameter.
     *
     * @param  NarrowedSite  $site
     */
    private static function admits(array $site, Node\Expr $subject, string $narrowTo): bool
    {
        return self::answerSubject($site['reachedWhen'], $subject, $narrowTo)?->evaluate(static fn (): ?bool => null) !== false
            && ($site['scope'] === null || ! $site['scope']->getType($subject)->isSuperTypeOf(new ObjectType($narrowTo))->no());
    }

    /** Whether the type is a response, or one of several. */
    private function isResponse(DType $type): bool
    {
        foreach ($type instanceof UnionT ? $type->members : [$type] as $member) {
            if (! $member instanceof ClassT || $this->refiner()->responseRoot($member->fqcn) === null) {
                return false;
            }
        }

        return true;
    }

    /** The parameter returned unchanged ({@see ParameterUse::echoed()}); a call on one hands it back only where it is a response. */
    private function echoed(?Node\Expr $expr, Scope $scope, CallableBody $body): ?string
    {
        $value = $expr === null ? null : ParameterUse::handedBack($expr);
        if ($value !== null && $value !== $expr) {
            if (! $this->isResponse($this->translator->translate($scope->getType($value)))) {
                return null;
            }
        }

        return ParameterUse::echoed($expr, $body->parameters, $body->nodes);
    }

    /** Whether the subject may hold another value where `$at` is reached: a rebound parameter, or `$this->{property}` assigned before. */
    private static function rebound(Node $at, ?Node\Expr $subject, CallableBody $body): bool
    {
        return $subject instanceof Variable && is_string($subject->name)
            ? ParameterUse::heldAt($at, [$subject->name], $body->nodes) === []
            : $subject instanceof Node\Expr\PropertyFetch && $subject->name instanceof Node\Identifier
                && ! ParameterUse::propertyHeldAt($at, $subject->name->toString(), $body->nodes);
    }

    /**
     * The first site in source order that either matches the guard exactly or produces a response; falls
     * back to the first satisfiable one for a genuinely all-delegating renderer.
     *
     * @param  list<NarrowedSite>  $satisfiable
     * @return NarrowedSite|null
     */
    private function chooseNarrowedSite(array $satisfiable, string $narrowTo): ?array
    {
        foreach ($satisfiable as $site) {
            if (NarrowingGuard::namesExactly($site['guard'], $narrowTo) || ! $site['delegates']) {
                return $site;
            }
        }

        return $satisfiable[0] ?? null;
    }

    /**
     * Expand a `match` body into one site per arm: guard = the `instanceof` classes the arm tests `$param`
     * against (a `default` arm, or a non-`instanceof` condition, is broad), type = the refined arm body. Arm
     * order is preserved via source position.
     *
     * A `match` on the subject's own class compares it whole, so an arm naming only classes the exception
     * cannot be is never reached. One naming a subclass may be, unless the class is exact.
     *
     * @param  Probes  $probes
     * @return list<NarrowedSite>
     */
    private function matchArmSites(Node\Expr\Match_ $match, ?Node\Expr $subject, Scope $scope, CallableBody $body, array $probes, CallableRef $callable, bool $every): array
    {
        $narrowTo = $callable->narrowType;
        $onClass = ! $every && $narrowTo !== null && $subject !== null && self::isClassOf($match->cond, $subject);

        $sites = [];
        foreach ($match->arms as $arm) {
            $guard = $arm->conds === null || $subject === null ? [] : $this->armInstanceofGuards($arm->conds, $subject, $scope);
            $rebound = self::rebound($arm->body, $subject, $body);
            if ($onClass && ! $rebound && $arm->conds !== null) {
                $named = array_map(static fn (Node\Expr $cond): array => $scope->getType($cond)->getConstantScalarValues(), $arm->conds);
                if (in_array([$narrowTo], $named, true)) {
                    $guard = [[$narrowTo]];
                } elseif (! in_array([], $named, true) && ! in_array($narrowTo, array_merge(...$named), true) && ! $this->mayBeSubclass(array_merge(...$named), $callable)) {
                    continue;
                }
            }
            // Reading an arm is the slow part, so one the class cannot reach is not read.
            if ($narrowTo !== null && ! $rebound && ! NarrowingGuard::satisfiedBy($guard, $narrowTo)) {
                continue;
            }
            $sites[] = $this->site($arm->body, $arm->body, $scope, $subject, $guard, $body, $probes, $every, $narrowTo, $rebound);
        }

        return $sites;
    }

    /**
     * Whether an arm for `$classes` may answer what is thrown as a subclass of the class asked about.
     *
     * @param  list<mixed>  $classes
     */
    private function mayBeSubclass(array $classes, CallableRef $callable): bool
    {
        $isNamed = false;
        foreach (array_filter($classes, is_string(...)) as $class) {
            // What it extends decides this, so a file on the way to its parent is read.
            array_map($this->refiner()->touchProject(...), DeclarationFiles::of($class));
            $isNamed = $isNamed || is_subclass_of($class, (string) $callable->narrowType);
        }
        $this->exactnessMatters = $this->exactnessMatters || $isNamed;

        return $isNamed && ! $callable->narrowsExactly;
    }

    /** Whether `$expr` is the class of the narrowed subject: `$e::class`, or `get_class($e)`. */
    private static function isClassOf(Node\Expr $expr, Node\Expr $subject): bool
    {
        if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name && $expr->name->toLowerString() === 'get_class') {
            $argument = $expr->args[0] ?? null;

            return $argument instanceof Node\Arg && self::isSubject($argument->value, $subject);
        }

        return $expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Expr && self::isSubject($expr->class, $subject);
    }

    /**
     * The arm's guard in the shape {@see NarrowingGuard} reads: `&&` requires both, `||` alternates, and
     * an arm's several conditions alternate too — `match (true) { $e instanceof A, $e instanceof B => … }`
     * fires for either, so folding them as requirements would leave both types answered by a later arm.
     * Anything that isn't an `instanceof` on the subject says nothing about it, which makes the alternative
     * it sits in reachable by anything.
     *
     * @param  array<Node\Expr>  $conds
     * @return list<list<string>>
     */
    private function armInstanceofGuards(array $conds, Node\Expr $subject, Scope $scope): array
    {
        $guard = null;
        foreach ($conds as $cond) {
            $condGuard = $this->condGuard($cond, $subject, $scope);
            $guard = $guard === null ? $condGuard : NarrowingGuard::anyOf($guard, $condGuard);
        }

        return $guard ?? [];
    }

    /**
     * @return list<list<string>>
     */
    private function condGuard(Node\Expr $node, Node\Expr $subject, Scope $scope): array
    {
        if ($node instanceof Node\Expr\Instanceof_
            && self::isSubject($node->expr, $subject)
            && $node->class instanceof Node\Name
        ) {
            return [[$scope->resolveName($node->class)]];
        }

        if ($node instanceof Node\Expr\BinaryOp\BooleanAnd || $node instanceof Node\Expr\BinaryOp\LogicalAnd) {
            return NarrowingGuard::allOf(
                $this->condGuard($node->left, $subject, $scope),
                $this->condGuard($node->right, $subject, $scope),
            );
        }

        if ($node instanceof Node\Expr\BinaryOp\BooleanOr || $node instanceof Node\Expr\BinaryOp\LogicalOr) {
            return NarrowingGuard::anyOf(
                $this->condGuard($node->left, $subject, $scope),
                $this->condGuard($node->right, $subject, $scope),
            );
        }

        // Every other expression — a comparison, a call, a negation — says nothing about the subject.
        return [];
    }

    private function isDelegation(DType $type): bool
    {
        return $type instanceof VoidT || $type instanceof NullT;
    }

    /**
     * Raised when the chosen site is a broad guard shadowing a later exact `instanceof` match, or two arms
     * claim the type exactly. An exact site with no rival is unambiguous, as is the ordinary
     * sequential-`instanceof`-plus-default shape.
     *
     * @param  list<NarrowedSite>  $satisfiable
     * @param  NarrowedSite|null  $chosen
     * @return list<Diagnostic>
     */
    private function narrowingAmbiguity(array $satisfiable, ?array $chosen, string $narrowTo, CallableRef $callable): array
    {
        if ($chosen === null) {
            return [];
        }

        $exactMatches = array_filter($satisfiable, static fn (array $s): bool => NarrowingGuard::namesExactly($s['guard'], $narrowTo));
        $chosenIsExact = NarrowingGuard::namesExactly($chosen['guard'], $narrowTo);

        $ambiguous = $chosenIsExact ? count($exactMatches) > 1 : $exactMatches !== [];
        if (! $ambiguous) {
            return [];
        }

        return [new Diagnostic(
            Severity::Info,
            'inference.ambiguous-narrowing',
            sprintf(
                'More than one return site is reachable when %s narrows to %s in %s; the first in source order was chosen and the recovered shape may be ambiguous.',
                $callable->narrowedSubject(),
                $narrowTo,
                $this->label($callable),
            ),
        )];
    }

    public function classMetadata(ClassRef $class): ClassMetadata
    {
        return $this->classMetadataFactory->forClass($class);
    }

    public function trace(ActionRef $action, TraceVisitor $visitor): TraceReport
    {
        if ($action->class === null) {
            // A closure located by line: its returns are the harvest (a `RateLimiter::for` closure folded
            // to a concrete limit). Walked in place, never interprocedurally — a limiter that delegates
            // its limit to a helper doesn't fold.
            if ($action->method === self::CLOSURE) {
                $this->traceClosure($action, $visitor);
            }

            return new TraceReport($this->constantFiles()->with([$action->file]));
        }

        $tracer = new Tracer(
            $this->adapter,
            $this->walks,
            $this->translator,
            $this->projectFilter,
            new CalleeResolver($this->adapter->reflectionProvider()),
            // Stateless; the expensive half it reads is the per-file analysis, which IS shared.
            new ReturnValueFolder($this->fileAnalyzer, $this->adapter->reflectionProvider()),
            $visitor,
            $this->config->traceDepth,
            $this->config->fileBudget,
            $this->config->vendorPath,
        );

        try {
            $tracer->run($action->class, $action->method, $action->file);
        } catch (Throwable) {
            // Best-effort: the visitor keeps what it harvested, the report keeps every file reached.
        }

        return new TraceReport($this->constantFiles()->with($tracer->visitedFiles()));
    }

    /**
     * Hand a closure's return expressions to the visitor with the flow-refined scope at each return, so it
     * folds them as it would inside a method walk. The closure is the one declared at the ref's line
     * ({@see FileAnalyzer::closureAt()}), and both shapes are handled: a full closure
     * (`ClosureReturnStatementsNode`, where `isAlwaysTerminating()` tells a fall-through body apart so a
     * limiter that doesn't always return stays unrecovered) and an arrow function (`InArrowFunctionNode`,
     * one implicit return).
     *
     * The visitor runs inside the pass, on the RAW live scope — `$statement->getScope()` for a full closure,
     * the callback scope itself for an arrow function — because a return's flow-refined scope is what folds
     * its expression, and nothing may be deferred: a raw scope is a lazy fiber scope that cannot type
     * expressions once its pass has ended.
     *
     * That raw scope is also why this is the one walk that goes straight to the adapter rather than through
     * {@see FileWalks}, and the reason is worth stating exactly, because the obvious one is wrong: a
     * STABILISED arrow-function scope answers after the pass perfectly well, so it is not that closures
     * cannot be replayed. It is that a recording holds only stabilised scopes, so it has nothing to hand a
     * visitor that must see the raw one.
     */
    private function traceClosure(ActionRef $action, TraceVisitor $visitor): void
    {
        $offset = $this->fileAnalyzer->closureAt($action->file, $action->line);
        if ($offset === null) {
            return;
        }

        try {
            $this->adapter->processFile($action->file, function (Node $node, Scope $scope) use ($offset, $visitor): void {
                // @phpstan-ignore phpstanApi.instanceofAssumption
                if ($node instanceof ClosureReturnStatementsNode
                    && $node->getClosureExpr()->getStartFilePos() === $offset
                ) {
                    if (! $node->getStatementResult()->isAlwaysTerminating()) {
                        return; // can fall through ⇒ conditional; nothing safe to fold
                    }
                    foreach ($node->getReturnStatements() as $statement) {
                        $expr = $statement->getReturnNode()->expr;
                        if ($expr !== null) {
                            $visitor->enterNode($expr, new TypeScopeImpl($statement->getScope(), $this->translator));
                        }
                    }

                    return;
                }

                // @phpstan-ignore phpstanApi.instanceofAssumption
                if ($node instanceof InArrowFunctionNode
                    && $node->getOriginalNode()->getStartFilePos() === $offset
                ) {
                    $visitor->enterNode($node->getOriginalNode()->expr, new TypeScopeImpl($scope, $this->translator));
                }
            });
        } catch (Throwable) {
            // Best-effort; the visitor keeps whatever it harvested.
        }
    }

    private function makeThrowAnalyzer(): ThrowAnalyzer
    {
        $cases = $this->caseStatus();
        $bodies = $this->classBodies ??= new AnalyzedBodies($this->fileAnalyzer, $cases);
        // Application scope for the two status READS, descend scope for the analyzer's own walk: how far
        // this build may descend is `project_paths`' question, and whether a declaration is the
        // application's is not. An exception class in a modular root is the application's, its file is
        // primed, and reading it grows no analysed set.
        $statuses = $this->httpExceptionStatus ??= SubclassStatus::ofHttpExceptions($bodies, $this->appFilter);

        return new ThrowAnalyzer(
            $this->adapter->reflectionProvider(),
            $this->projectFilter,
            $this->appFilter,
            $this->declaredFilter,
            $this->fileAnalyzer,
            $this->config->knownThrowers,
            new CalleeResolver($this->adapter->reflectionProvider()),
            $statuses,
            $this->factoryStatus ??= new FactoryStatus($statuses, $bodies, $this->appFilter),
            $cases,
            $this->labels,
            $this->config->throwDepth,
            $this->siteShapes(...),
            $this->carriedResponses ??= new CarriedResponses(new ParentArgument($bodies, $this->appFilter), $bodies, $this->fileAnalyzer, $this->appFilter),
        );
    }

    private function declarations(): ComponentDeclarations
    {
        return $this->declarations ??= new ComponentDeclarations($this->adapter->reflectionProvider());
    }

    /** One fold for a status read off an enum case, shared by the throw and response tiers. */
    private function caseStatus(): CaseStatus
    {
        return $this->caseStatus ??= new CaseStatus($this->fileAnalyzer, $this->appFilter);
    }

    private function refiner(): ResponseShapeRefiner
    {
        return $this->refiner ??= new ResponseShapeRefiner(
            $this->adapter,
            $this->translator,
            $this->fileAnalyzer,
            new CalleeResolver($this->adapter->reflectionProvider()),
            // Application scope, not $this->projectFilter: render helpers can live in any primed app
            // root (`Modules\…`), outside the descend scope the QB trace and throw descent walk by.
            // Vendor still never folds.
            $this->appFilter,
            $this->adapter->reflectionProvider(),
            $this->caseStatus(),
            $this->classMetadataFactory,
            $this->config->traceDepth,
            $this->config->fileBudget,
        );
    }

    private function selfLabel(ActionRef $action): string
    {
        $class = $action->class !== null
            ? Fqcn::short($action->class)
            : basename($action->file, '.php');

        return $class.'::'.$action->method;
    }
}
