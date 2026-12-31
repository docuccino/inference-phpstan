<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support;

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\ClassMetadata;
use RuntimeException;

/**
 * Drives the {@see engine-runner.php} subprocess against `tests/fixture-app/app/` and decodes its JSON
 * result. This keeps the fixture app's Laravel/Larastan out of the Pest process (they clash over
 * symfony/console) and mirrors how the engine really runs — inside the host app's own process.
 */
final class FixtureRunner
{
    public static function appRoot(): string
    {
        return dirname(__DIR__, 4).'/tests/fixture-app/app';
    }

    private static function runner(): string
    {
        return dirname(__DIR__).'/bin/engine-runner.php';
    }

    public static function available(): bool
    {
        $app = self::appRoot();

        return is_file($app.'/vendor/autoload.php')
            && is_file($app.'/vendor/larastan/larastan/extension.neon')
            && is_file($app.'/app/Http/Controllers/SpikeController.php')
            && is_file(self::runner());
    }

    public static function path(string $relative): string
    {
        return self::appRoot().'/'.ltrim($relative, '/');
    }

    /**
     * @return array<string, mixed>
     */
    public static function analyze(string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke('analyze', self::path($controllerRelPath), $class, $method);
    }

    /**
     * As {@see analyze()}, with core's docblock parser built before the engine, plus `phpDocParserCopies`:
     * the copies of phpdoc-parser (`phar`, `vendor`) the process's loaded classes came from.
     *
     * @return array<string, mixed>
     */
    public static function analyzeCoreFirst(string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke('analyze-core-first', self::path($controllerRelPath), $class, $method);
    }

    /**
     * Every named method analysed by ONE engine, keyed by method name — the shape a sweep over a whole
     * controller needs, since a subprocess per action pays for a container boot per action.
     *
     * @param  list<string>  $methods
     * @return array<string, mixed>
     */
    public static function analyzeMany(string $controllerRelPath, string $class, array $methods): array
    {
        return self::invoke('analyze-many', self::path($controllerRelPath), $class, implode(',', $methods));
    }

    /**
     * Every public action of the named controllers, asked of forked copies of ONE booted engine three ways:
     * `forward` (all, in order), `reversed` (all, backwards) and `alone` (each controller in a fork of its
     * own). Each way maps `Class::method` to the serialized analysis — what a build's workers depend on
     * being the same whichever units a worker claims, and in whatever order.
     *
     * @return array<string, mixed>
     */
    public static function analyzeForked(string ...$classes): array
    {
        return self::invoke('analyze-forked', '', implode(',', $classes), '');
    }

    /**
     * What one method returns, and the files inside a phar the engine has open once it has said so.
     *
     * @return array<string, mixed>
     */
    public static function openPhars(string $relPath, string $class, string $method): array
    {
        return self::invoke('open-phars', self::path($relPath), $class, $method);
    }

    /**
     * As {@see analyzeMany()}, but with descent pinned back to `app/` — an install that wrote
     * `engine.project_paths` itself and so descends less far than the roots it declares. The only
     * population left that a narrowed-scope notice can come from.
     *
     * @param  list<string>  $methods
     * @return array<string, mixed>
     */
    public static function analyzeManyNarrow(string $controllerRelPath, string $class, array $methods): array
    {
        return self::invoke('analyze-many-narrow', self::path($controllerRelPath), $class, implode(',', $methods));
    }

    /**
     * As {@see analyze()}, but with an application PHPStan config file handed to the builder — the
     * `engine.config` escape hatch, all the way through to the generated neon's `includes`.
     *
     * @return array<string, mixed>
     */
    public static function analyzeWithConfig(string $controllerRelPath, string $class, string $method, string $userNeon): array
    {
        return self::invoke('analyze-with-config', self::path($controllerRelPath), $class, $method, $userNeon);
    }

    /**
     * Ask ONE engine for the same action twice, then for `$otherMethod` on the same class — the shape of
     * an export run, where every version document asks the identical {@see ActionRef} sequence. Returns
     * the three serialized analyses plus what the engine did with them:
     * `repeatIsMemoised` (the second ask got the first ask's own object), `otherIsSeparate`, and the
     * closure pair whose `symbol()` collides but whose analyses must not.
     *
     * @return array<string, mixed>
     */
    public static function analyzeRepeat(string $controllerRelPath, string $class, string $method, string $otherMethod): array
    {
        return self::invoke('analyze-repeat', self::path($controllerRelPath), $class, $method, $otherMethod);
    }

    /**
     * @return array<string, mixed>
     */
    public static function traceQb(string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke('trace-qb', self::path($controllerRelPath), $class, $method);
    }

    /**
     * As {@see traceQb()}, but the action is ANALYSED first, so the controller's walk is recorded by the
     * method harvest and both traces are served from that recording. Returns
     * `{returns, passes, first, second}`, where each trace's harvest has the same shape {@see traceQb()}
     * returns — which is what makes the two comparable — and `passes` is how many live walks the action's
     * own file cost across all three asks.
     *
     * @return array<string, mixed>
     */
    public static function traceQbReplay(string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke('trace-qb-replay', self::path($controllerRelPath), $class, $method);
    }

    /**
     * As {@see traceQb()} under mutated descent bounds, plus the dependency files the walk reported.
     * The bounds are what makes the Tracer's reachability frontier measurable: a budget or a depth one
     * short of the chain has to stop recovering exactly the fact the missing hop was carrying.
     *
     * @return array<string, mixed>
     */
    public static function traceQbBounds(int $fileBudget, int $traceDepth, string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke(
            'trace-qb-bounds',
            (string) $fileBudget,
            (string) $traceDepth,
            self::path($controllerRelPath),
            $class,
            $method,
        );
    }

    /**
     * Trace a controller with the real QueryBuilderTraceVisitor, then enrich its exact filters with the
     * real FilterColumnResolver: returns the recovered subject model plus, per filter, the resolved
     * column cast shape (enum FQCN + backing values + case descriptions, or a native scalar schema).
     *
     * @return array<string, mixed>
     */
    public static function traceQbEnrich(string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke('trace-qb-enrich', self::path($controllerRelPath), $class, $method);
    }

    /**
     * Trace a class's `rules()` with the real RulesMethodVisitor: returns each field's rule
     * names/params/note (so a `Rule::enum(...)` descriptor's backing values + FQCN are visible), the
     * fields that are present but unrecoverable, and the ones that recovered minus a widened constraint.
     *
     * @return array<string, mixed>
     */
    public static function traceRules(string $relPath, string $class, string $method): array
    {
        return self::invoke('trace-rules', self::path($relPath), $class, $method);
    }

    /**
     * Trace a controller action with the real InlineRulesVisitor: the engine's bounded descent has to
     * reach a `Validator::make($data, [...])` inside a Queries class one hop away and recover its rule
     * array. Same shape as {@see traceRules()}, a rule of the `$explained` class carrying its arguments.
     *
     * @return array<string, mixed>
     */
    public static function traceInlineRules(string $relPath, string $class, string $method, string $explained = ''): array
    {
        return self::invoke('trace-inline-rules', self::path($relPath), $class, $method, $explained);
    }

    /**
     * Trace a controller action with the real FileResponseVisitor: returns, per recovered call, the
     * response class it hands back plus the media type, body schema, disposition and filename it proves.
     *
     * @return list<array<string, mixed>>
     */
    public static function traceFileResponses(string $controllerRelPath, string $class, string $method): array
    {
        $calls = self::invoke('trace-file-responses', self::path($controllerRelPath), $class, $method)['calls'] ?? [];

        return is_array($calls) ? array_values(array_filter($calls, 'is_array')) : [];
    }

    /**
     * Trace a controller with the shared PaginationTerminalVisitor over the `jsonPaginate` terminal:
     * returns whether it reached the terminal, plus the folded per-call-site overrides
     * (`maxResults`/`defaultSize`, from the outermost call's int args).
     *
     * @return array<string, mixed>
     */
    public static function traceJsonApiPaginate(string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke('trace-json-api-paginate', self::path($controllerRelPath), $class, $method);
    }

    /**
     * Trace a controller with the PaginationTerminalVisitor over the resource paginating terminals:
     * returns whether it reached a `paginate`/`simplePaginate`/`cursorPaginate` terminal, and its kind.
     *
     * @return array<string, mixed>
     */
    public static function tracePaginationTerminal(string $controllerRelPath, string $class, string $method): array
    {
        return self::invoke('trace-pagination-terminal', self::path($controllerRelPath), $class, $method);
    }

    /**
     * Run the request-header producer over an action on the real engine: the header parameters it
     * publishes (`required`, `type`) by name, and the basenames of the files it made the route depend on.
     *
     * @return array<string, mixed>
     */
    public static function requestHeaders(string $controllerRelPath, string $class, string $method, string $formRequest = ''): array
    {
        return self::invoke('request-headers', self::path($controllerRelPath), $class, $method, $formRequest);
    }

    /**
     * The statuses an action's 200 becomes once CreatedResourceResponsesExtension has asked whether the model
     * it answers with was just stored, and the files that rests on.
     *
     * @return array<string, mixed>
     */
    public static function traceCreatedResource(string $controllerRelPath, string $class, string $method, string $verb = 'POST'): array
    {
        return self::invoke('trace-created-resource', self::path($controllerRelPath), $class, $method, $verb);
    }

    /**
     * Trace a controller with the WrappedCollectionVisitor: whether every construction of `$collection` the
     * walk sees wraps a plain list.
     *
     * @return array<string, mixed>
     */
    public static function traceWrappedCollection(string $controllerRelPath, string $class, string $method, string $collection): array
    {
        return self::invoke('trace-wrapped-collection', self::path($controllerRelPath), $class, $method, $collection);
    }

    /**
     * Trace a controller with the ResourceModelVisitor: the one model every construction of `$resource`
     * the walk sees is built around, or null.
     *
     * @return array<string, mixed>
     */
    public static function traceResourceModels(string $controllerRelPath, string $class, string $method, string $resource): array
    {
        return self::invoke('trace-resource-models', self::path($controllerRelPath), $class, $method, $resource);
    }

    /**
     * Trace a controller with the DataSourceVisitor: what each construction of `$data` the walk sees is
     * built from, or null where it sees none.
     *
     * @return array<string, mixed>
     */
    public static function traceDataSources(string $controllerRelPath, string $class, string $method, string $data): array
    {
        return self::invoke('trace-data-sources', self::path($controllerRelPath), $class, $method, $data);
    }

    /**
     * Trace a closure located by start line with the {@see ClosureReturnProbe}: returns one entry per
     * return expression the engine handed over, with its node kind and the scope's type for it.
     *
     * @return array<string, mixed>
     */
    public static function traceClosure(string $relPath, int $line): array
    {
        return self::invoke('trace-closure', self::path($relPath), '', '{closure}', (string) $line);
    }

    /**
     * Serialized {@see ActionAnalysis} for each closure route action at the named lines — the
     * `{closure}` action a router's closure reflects to — every one asked of ONE engine, keyed by line.
     *
     * @param  list<int>  $lines
     * @return array<string, mixed>
     */
    public static function analyzeClosures(string $relPath, array $lines): array
    {
        return self::invoke('analyze-closures', self::path($relPath), '', implode(',', $lines));
    }

    /**
     * Serialized {@see ClassMetadata} for a class (property names + reflected types). The file argument
     * is unused in this mode.
     *
     * @return array<string, mixed>
     */
    public static function classMetadata(string $class): array
    {
        return self::invoke('class-metadata', '', $class, '');
    }

    /**
     * Serialized {@see ActionAnalysis} for a non-action callable: either a method (pass
     * `$class`+`$method`, optionally a narrowing `$param`+`$narrowType`) or a closure located by line
     * (pass `$line` with an empty `$class`/`$method`).
     *
     * @return array<string, mixed>
     */
    public static function analyzeCallable(
        string $relPath,
        string $class,
        string $method,
        int $line = 0,
        string $param = '',
        string $narrowType = '',
        bool $every = false,
        bool $returnsExceptions = false,
        bool $exactly = false,
    ): array {
        $mode = $returnsExceptions ? 'exceptions' : ($every ? 'every' : ($exactly ? 'exactly' : ''));

        return self::invoke('analyze-callable', self::path($relPath), $class, $method, (string) $line, $param, $narrowType, $mode);
    }

    /** Whether one engine analyses a method once for a class itself and for a class or its subclasses. */
    public static function sharesExactness(string $relPath, string $class, string $method, string $param, string $narrowType): bool
    {
        return self::invoke('analyze-exactness', self::path($relPath), $class, $method, '0', $param, $narrowType)['isShared'] === true;
    }

    /**
     * Analyse two callables through one engine under tiny descent bounds, so a shared helper truncates on
     * a bound-spending path and has headroom on a direct one — the refiner's "only serve a memo entry the
     * caller could have earned" guard, on either bound. Returns `{first, second}` analyses.
     *
     * This mode's paths go to the runner as-is rather than through {@see path()}, so pass them relative
     * to the fixture app root (e.g. `app/Support/BudgetRenderer.php`).
     *
     * @param  array{0: string, 1: string, 2: string}  $first  [relPath, class, method]
     * @param  array{0: string, 1: string, 2: string}  $second  [relPath, class, method]
     * @return array<string, mixed>
     */
    public static function refinePair(int $fileBudget, int $traceDepth, array $first, array $second): array
    {
        return self::invoke(
            'refine-pair',
            (string) $fileBudget,
            (string) $traceDepth,
            $first[0],
            $first[1],
            $first[2],
            $second[0],
            $second[1],
            $second[2],
        );
    }

    /**
     * Resolve each named Data class's success status with the real adapter resolver, once per route,
     * against the real engine. Returns `statuses` and `diagnostics`, both keyed by class: each class's
     * statuses are keyed by route, holding the resolved status list plus a `.files` entry naming the
     * dependency files the fold recorded, and its diagnostics are every code raised. One invocation
     * covers several classes because booting a PHPStan container costs more than the analyses do.
     *
     * @return array<string, mixed>
     */
    public static function dataResponseStatuses(string $relPath, string ...$classes): array
    {
        return self::invoke('data-response-status', self::path($relPath), implode(',', $classes), '');
    }

    /**
     * Each named document built in turn in ONE process, through the adapter's own contract assertions, as a
     * test suite holding several documents to their artifacts builds them: every path's response statuses,
     * keyed by document. `$perTest` boots an application for each, as each test of a suite gets one.
     *
     * @param  list<string>  $documents
     * @return array<string, mixed>
     */
    public static function contractBuilds(array $documents, bool $perTest = false): array
    {
        return self::invoke('contract-builds', '', '', implode(',', $documents), $perTest ? 'per-test' : '');
    }

    /**
     * @return array<string, mixed>
     */
    private static function invoke(string $mode, string $file, string $class, string $method, string ...$extra): array
    {
        // The engine cold-compiles a PHPStan container and analyses the whole Laravel+Larastan app, so
        // it needs a generous memory ceiling. pcov is off because subprocess coverage is invisible
        // anyway (docs/testing.md) and only slows the run down. stderr goes to a temp file so an
        // OOM/fatal surfaces in the failure message rather than an opaque "produced no result: ''".
        $stderrFile = tempnam(sys_get_temp_dir(), 'docuccino-runner-stderr-');

        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d', 'memory_limit=2G',
            '-d', 'pcov.enabled=0',
            self::runner(),
            $mode,
            $file,
            $class,
            $method,
            ...$extra,
        ])).($stderrFile !== false ? ' 2>'.escapeshellarg($stderrFile) : ' 2>/dev/null');

        $output = shell_exec($command);

        $stderr = '';
        if ($stderrFile !== false) {
            $stderr = (string) @file_get_contents($stderrFile);
            @unlink($stderrFile);
        }

        if (! is_string($output) || ! str_contains($output, '@@RESULT@@')) {
            throw new RuntimeException(sprintf(
                "engine-runner produced no result.\n  mode: %s\n  stdout: %s\n  stderr: %s",
                $mode,
                var_export($output, true),
                $stderr === '' ? '(empty)' : trim($stderr),
            ));
        }

        $json = substr($output, strpos($output, '@@RESULT@@') + strlen('@@RESULT@@'));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim($json), true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
