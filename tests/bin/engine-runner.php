<?php

declare(strict_types=1);

/*
 * Fixture-app engine runner (integration-test subprocess).
 *
 * The engine runs inside the host Laravel app's process using the host app's vendor,
 * exactly as it does in production. Booting it in-process from the root Pest run isn't
 * viable: Pest pulls its own symfony/console, which collides with the fixture app's
 * Laravel console when both vendors are active. So the integration tests shell out to
 * this runner, which loads only the fixture app's autoloader plus a hand-registered
 * PSR-4 map for the docuccino packages under test.
 *
 * Usage (one mode per invocation — each maps 1:1 onto a FixtureRunner method):
 *   php engine-runner.php analyze                   <controllerFile> <class> <method>
 *   php engine-runner.php analyze-with-config       <controllerFile> <class> <method> <userNeon>
 *   php engine-runner.php analyze-core-first        <controllerFile> <class> <method>
 *   php engine-runner.php analyze-repeat           <controllerFile> <class> <method> <otherMethod>
 *   php engine-runner.php analyze-many              <controllerFile> <class> <method,method,…>
 *   php engine-runner.php analyze-many-narrow       <controllerFile> <class> <method,method,…>
 *   php engine-runner.php open-phars                <file>           <class>           <method>
 *   php engine-runner.php analyze-forked            <ignored>        <class[,class…]> <ignored>
 *   php engine-runner.php analyze-callable          <file> <class> <method> <line> <narrowParam|$this->property> <narrowType> [every|exceptions|exactly]
 *   php engine-runner.php refine-pair               <fileBudget> <traceDepth> <file1> <class1> <method1> <file2> <class2> <method2>
 *   php engine-runner.php class-metadata            <ignored>        <class>
 *   php engine-runner.php trace-qb                  <controllerFile> <class> <method>
 *   php engine-runner.php trace-qb-replay           <controllerFile> <class> <method>
 *   php engine-runner.php trace-qb-enrich           <controllerFile> <class> <method>
 *   php engine-runner.php trace-qb-bounds           <fileBudget> <traceDepth> <controllerFile> <class> <method>
 *   php engine-runner.php trace-rules               <file> <class> <method>
 *   php engine-runner.php trace-inline-rules        <controllerFile> <class> <method> [explainedRuleClass]
 *   php engine-runner.php trace-json-api-paginate   <controllerFile> <class> <method>
 *   php engine-runner.php trace-pagination-terminal <controllerFile> <class> <method>
 *   php engine-runner.php trace-created-resource    <controllerFile> <class> <method> [verb]
 *   php engine-runner.php trace-wrapped-collection  <controllerFile> <class> <method> <collectionFqcn>
 *   php engine-runner.php trace-resource-models     <controllerFile> <class> <method> <resourceFqcn>
 *   php engine-runner.php trace-data-sources        <controllerFile> <class> <method> <dataFqcn>
 *   php engine-runner.php data-response-status      <dataFile>       <class[,class…]> <ignored>
 *   php engine-runner.php trace-file-responses      <controllerFile> <class> <method>
 *   php engine-runner.php trace-closure             <file> <ignored> <ignored> <line>
 *   php engine-runner.php analyze-closures          <file> <ignored> <line[,line…]>
 *   php engine-runner.php request-headers           <controllerFile> <class> <method> <formRequest>
 *   php engine-runner.php contract-builds           <ignored>        <ignored> <document,document,…> [per-test]
 *
 * Dispatch stays a `match ($mode)` rather than a mode => factory table — each arm is a thin
 * visitor probe and a test-only harness doesn't warrant the indirection. Revisit if the mode
 * set keeps growing.
 *
 * Emits `@@RESULT@@` followed by a single JSON line, so any incidental host output before
 * it is ignored by the caller.
 */

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Extensions\Schema\EnumReflection;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\CallableRef;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Support\AtomicFile;
use Docuccino\Core\TypeGrammar\PhpDocParserStack;
use Docuccino\Inference\PhpStan\Analysis\EngineConfig;
use Docuccino\Inference\PhpStan\Analysis\PhpStanEngineFactory;
use Docuccino\Inference\PhpStan\Analysis\PhpStanTypeEngineBuilder;
use Docuccino\Inference\PhpStan\Runtime\RuntimeAdapter;
use Docuccino\Inference\PhpStan\Runtime\RuntimeAdapterFactory;
use Docuccino\Inference\PhpStan\Runtime\RuntimeConfig;
use Docuccino\Inference\PhpStan\Tests\Support\ClosureReturnProbe;
use Docuccino\Inference\PhpStan\Tests\Support\CountingRuntimeAdapter;
use Docuccino\Inference\PhpStan\Tests\Support\PharReads;
use Docuccino\Inference\PhpStan\Tests\Support\QueryBuilderProbe;
use Docuccino\Laravel\Engine\AnalysisScopes;
use Docuccino\Laravel\Extensions\FileResponseCall;
use Docuccino\Laravel\Extensions\FileResponseVisitor;
use Docuccino\Laravel\Extensions\RequestHeadersExtension;
use Docuccino\Laravel\Integrations\ApiResources\CreatedResourceResponsesExtension;
use Docuccino\Laravel\Integrations\ApiResources\WrappedCollectionVisitor;
use Docuccino\Laravel\Integrations\FormRequest\ConstValueToRules;
use Docuccino\Laravel\Integrations\FormRequest\InlineRulesVisitor;
use Docuccino\Laravel\Integrations\FormRequest\RulesMethodVisitor;
use Docuccino\Laravel\Integrations\QueryBuilder\FilterColumn;
use Docuccino\Laravel\Integrations\QueryBuilder\FilterColumnResolver;
use Docuccino\Laravel\Integrations\QueryBuilder\QbBuilderRoots;
use Docuccino\Laravel\Integrations\QueryBuilder\QbEntry;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderTraceVisitor;
use Docuccino\Laravel\Integrations\QueryBuilder\ScopeParameterResolver;
use Docuccino\Laravel\Integrations\SpatieData\DataResponseStatus;
use Docuccino\Laravel\Integrations\Support\PaginationTerminalVisitor;
use Docuccino\Laravel\Integrations\Validation\CustomRuleReader;
use Docuccino\Laravel\Links\DataConstruction;
use Docuccino\Laravel\Links\DataSourceVisitor;
use Docuccino\Laravel\Links\ResourceModelVisitor;

$repoRoot = dirname(__DIR__, 4);
$app = $repoRoot.'/tests/fixture-app/app';

require $app.'/vendor/autoload.php';

// Hand-registered PSR-4 for the packages under test — no root composer vendor is loaded
// here, so the only phpstan/php-parser in play is the fixture app's.
spl_autoload_register(static function (string $class) use ($repoRoot): void {
    $map = [
        'Docuccino\\Attributes\\' => $repoRoot.'/php/attributes/src/',
        'Docuccino\\Core\\' => $repoRoot.'/php/core/src/',
        'Docuccino\\Inference\\PhpStan\\Tests\\' => $repoRoot.'/php/inference-phpstan/tests/',
        'Docuccino\\Inference\\PhpStan\\' => $repoRoot.'/php/inference-phpstan/src/',
        // Several adapter-side trace visitors (QB, json-api-paginate, pagination terminal, rules,
        // created-resource) run here to prove terminal/receiver matching and rule/column recovery on
        // the real engine. They import only core + php-parser (plus their own dep-free facts/config),
        // so the fixture app's phpstan/php-parser stays the only one in play — which is what makes
        // mapping all of `Docuccino\Laravel\` here sound.
        'Docuccino\\Laravel\\' => $repoRoot.'/php/laravel/src/',
        // The JSON Schema validator a build checks its document with, which the fixture app does not
        // install; it shares nothing with the analyser.
        'Opis\\JsonSchema\\' => $repoRoot.'/vendor/opis/json-schema/src/',
        'Opis\\String\\' => $repoRoot.'/vendor/opis/string/src/',
        'Opis\\Uri\\' => $repoRoot.'/vendor/opis/uri/src/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $relative = substr($class, strlen($prefix));
            $file = $dir.str_replace('\\', '/', $relative).'.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});

$mode = $argv[1] ?? '';
$file = $argv[2] ?? '';
$class = $argv[3] ?? '';
$method = $argv[4] ?? '';
$line = (int) ($argv[5] ?? 0);
$narrowParam = ($argv[6] ?? '') === '' ? null : $argv[6];
// `$this->name` narrows that property of the analysed object rather than a parameter.
$narrowProperty = $narrowParam !== null && str_starts_with($narrowParam, '$this->') ? substr($narrowParam, 7) : null;
$narrowParam = $narrowProperty === null ? $narrowParam : null;
$narrowType = ($argv[7] ?? '') === '' ? null : $argv[7];
$narrowToEvery = ($argv[8] ?? '') === 'every';
$returnsExceptions = ($argv[8] ?? '') === 'exceptions';

// trace-qb-bounds leads with the two descent bounds, the way refine-pair does, so its action arrives
// two positions further along.
if ($mode === 'trace-qb-bounds') {
    $file = $argv[4] ?? '';
    $class = $argv[5] ?? '';
    $method = $argv[6] ?? '';
}

// A unique tmp dir per invocation. PID alone is reused across the many subprocesses a
// fixture-group run forks, which breaks RuntimeConfig's isolated-per-invocation contract;
// uniqid() makes it collision-free. Cleaned up on shutdown so runs don't leak.
$tmp = sys_get_temp_dir().'/docuccino-runner-'.getmypid().'-'.uniqid('', true);
@mkdir($tmp, 0777, true);

register_shutdown_function(static function () use ($tmp): void {
    if (! is_dir($tmp)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $entry) {
        /** @var SplFileInfo $entry */
        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($tmp);
});

// contract-builds boots no engine of its own: each document's build resolves one, as a test's does
// (`contract-builds.php`).
if ($mode === 'contract-builds') {
    require __DIR__.'/contract-builds.php';
    fwrite(STDOUT, "\n@@RESULT@@".json_encode(contractBuilds($app, $tmp, explode(',', $method), ($argv[5] ?? '') === 'per-test'), JSON_THROW_ON_ERROR)."\n");

    exit(0);
}

// refine-pair and trace-qb-bounds drive the engine with a tiny per-analysis file budget (argv[2]) and
// descent depth (argv[3]): the first so a shared helper truncates on a budget-spending path and has
// headroom on a direct one (the ResponseShapeRefiner's memo-headroom guard), the second so the Tracer's
// own reachability frontier can be measured at each bound. Every other mode keeps the real defaults (40 / 4).
$engineConfig = EngineConfig::forProjectWithVendor($app.'/vendor', $app.'/app', $app.'/modules');
$boundedModes = ['refine-pair', 'trace-qb-bounds'];
if (in_array($mode, $boundedModes, true)) {
    $engineConfig = new EngineConfig(
        $engineConfig->projectPaths,
        $engineConfig->knownThrowers,
        max(1, (int) ($argv[3] ?? 4)),
        $engineConfig->throwDepth,
        max(1, (int) ($argv[2] ?? 2)),
        $engineConfig->vendorPath,
    );
}

// Every unbounded mode boots through the package's public entry point — the same TypeEngineBuilder
// seam an adapter probes for — so the real path proves the seam too. The two bounded modes need a
// hand-built EngineConfig (the bounds above), which the builder deliberately doesn't expose, so they
// go through the factory directly.
//
// Both scopes come off the fixture app's own `composer.json` through `AnalysisScopes` — the adapter's
// own class, not a restatement of it, so the runner cannot drift from what an installed default does
// and a throw a modular callee raises is read here for the reason it is read in a real application.
// (`fixtureDescends()` in tests/Pest.php IS a deliberate restatement: a guard that asked this code for
// its own rule would agree with whatever the code did.) vendorPath still lets a QB trace follow a
// QueryBuilder-return-type hop into a primed class outside either scope, never into vendor.
//
// `analyze-many-narrow` is the one mode that pins descent back to `app/`: the population of an install
// that wrote `project_paths` itself, which is the only thing that still produces a narrowed-scope
// notice now that the default is the declared set.
//
// analyze-with-config hands the builder a user neon (argv[5]) — the app's own PHPStan config, which
// the generated one includes.
//
// trace-qb-replay counts the passes each file costs, so it builds through an adapter factory that wraps
// what the real one produced. The rest of the wiring is the real builder's, which is the point: the count
// only comes out at 1 if PhpStanEngineFactory gave the method harvest and every trace the SAME recorder.
/** @var list<CountingRuntimeAdapter> $countedAdapters */
$countedAdapters = [];
$adapterFactory = new class($countedAdapters) extends RuntimeAdapterFactory
{
    /** @param  list<CountingRuntimeAdapter>  $adapters */
    public function __construct(private array &$adapters) {}

    public function create(RuntimeConfig $config): RuntimeAdapter
    {
        return $this->adapters[] = new CountingRuntimeAdapter(parent::create($config));
    }
};

// analyze-core-first builds core's docblock parser before the engine exists, as a build does when it reads a
// route's docblock before the first action is analysed.
if ($mode === 'analyze-core-first') {
    new PhpDocParserStack;
}

$scopes = new AnalysisScopes($app);
$declaredPaths = $scopes->declared();
$descendPaths = $mode === 'analyze-many-narrow'
    ? $scopes->descend(['project_paths' => ['app']])
    : $declaredPaths;
$primePaths = $scopes->prime($descendPaths);

$engine = in_array($mode, $boundedModes, true)
    ? (new PhpStanEngineFactory)->create(
        new RuntimeConfig($app, $tmp, PHP_VERSION_ID, $primePaths),
        $engineConfig,
    )
    : (new PhpStanTypeEngineBuilder($mode === 'trace-qb-replay'
        ? new PhpStanEngineFactory($adapterFactory)
        : new PhpStanEngineFactory))->build(
            projectRoot: $app,
            tmpDir: $tmp,
            vendorPath: $app.'/vendor',
            primePaths: $primePaths,
            descendPaths: $descendPaths,
            declaredPaths: $declaredPaths,
            configFile: $mode === 'analyze-with-config' ? ($argv[5] ?? null) : null,
        );

$ref = new ActionRef($file, $class === '' ? null : $class, $method);

// Shared by trace-qb and trace-qb-replay, whose whole point is that the two harvests are comparable.
$qbHarvest = static function () use ($engine, $ref): array {
    $probe = new QueryBuilderProbe;
    $engine->trace($ref, $probe);

    return [
        'filters' => $probe->allowedFilters,
        'sorts' => $probe->allowedSorts,
        'default' => $probe->defaultSort,
        'terminals' => $probe->terminals,
        'paginates' => $probe->paginates(),
        'perPage' => $probe->recoveredPerPage(),
        'outermost' => $probe->outermostTerminal()['terminal'] ?? null,
    ];
};

$result = match ($mode) {
    'analyze', 'analyze-with-config' => $engine->analyzeAction($ref)->toArray(),
    // Which copy of phpdoc-parser each loaded class came from — the phar's or the application's. PHP names an
    // anonymous class after its parent, so PHPStan's own extending a parser class are left out.
    'analyze-core-first' => [...$engine->analyzeAction($ref)->toArray(), 'phpDocParserCopies' => (static function (array $copies): array {
        $copies = array_values(array_unique($copies));
        sort($copies);

        return $copies;
    })(array_map(
        static fn (string $class): string => str_starts_with((string) (new ReflectionClass($class))->getFileName(), 'phar://') ? 'phar' : 'vendor',
        array_values(array_filter(
            [...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()],
            static fn (string $class): bool => str_starts_with($class, 'PHPStan\\PhpDocParser\\') && ! str_contains($class, '@anonymous'),
        )),
    ))],
    // One engine, the same ActionRef twice — what every version document in an export run does. The
    // engine's per-ref memo has to serve the second ask the FIRST ask's own object (nothing else can
    // return an identical instance, since both the analysis and its failure arm always construct a new
    // ActionAnalysis), while a different ref, and two closure refs that share a `symbol()`, each get
    // their own. The serialized asks go back too, so the caller can hold them against a cold run's.
    // One boot, every method named — the sweep the reconciliation guard reads. A subprocess per action
    // would be the same answer at fifty times the container boots.
    'analyze-many', 'analyze-many-narrow' => (static function () use ($engine, $file, $class, $method): array {
        $out = [];
        foreach (explode(',', $method) as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $out[$name] = $engine->analyzeAction(new ActionRef($file, $class === '' ? null : $class, $name))->toArray();
        }

        return $out;
    })(),
    // A cold build's workers are forked copies of one booted engine, each asking whatever units it claims in
    // whatever order it claims them. So every public action of the named controllers is analysed and traced
    // three ways, each in a fork of this engine: all of them in order, all of them in reverse, and each
    // controller in a fork of its own — a worker that only ever got that one unit. Every answer goes back, per
    // way, for the caller to hold equal. The trace is the Query-Builder probe's, which a recorded walk of the
    // file answers after the analysis made it. A fork ends with SIGKILL, as a worker does: grpc hangs a child
    // that reaches module shutdown.
    'analyze-forked' => (static function () use ($engine, $class, $tmp): array {
        $units = [];
        foreach (explode(',', $class) as $fqcn) {
            $reflection = new ReflectionClass($fqcn);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $action) {
                if ($action->getDeclaringClass()->getName() === $fqcn && ! $action->isStatic() && ! str_starts_with($action->getName(), '__')) {
                    $units[$fqcn][] = new ActionRef((string) $reflection->getFileName(), $fqcn, $action->getName());
                }
            }
        }

        $every = array_merge(...array_values($units));
        $ways = ['forward' => [$every], 'reversed' => [array_reverse($every)], 'alone' => array_values($units)];

        $forks = [];
        foreach ($ways as $way => $batches) {
            foreach ($batches as $index => $batch) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    $answers = [];
                    foreach ($batch as $action) {
                        $analysis = $engine->analyzeAction($action)->toArray();
                        $probe = new QueryBuilderProbe;
                        $report = $engine->trace($action, $probe);
                        $answers[$action->class.'::'.$action->method] = [
                            'analysis' => $analysis,
                            'trace' => [$probe->allowedFilters, $probe->allowedSorts, $probe->defaultSort, $probe->terminals, $report->dependencyFiles],
                        ];
                    }
                    AtomicFile::write($tmp.'/'.$way.'-'.$index.'.json', json_encode($answers, JSON_THROW_ON_ERROR));
                    posix_kill(posix_getpid(), SIGKILL);
                }
                $forks[] = $pid;
            }
        }

        foreach ($forks as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $answered = [];
        foreach ($ways as $way => $batches) {
            $answered[$way] = [];
            foreach (array_keys($batches) as $index) {
                $answers = json_decode((string) @file_get_contents($tmp.'/'.$way.'-'.$index.'.json'), true);
                $answered[$way] += is_array($answers) ? $answers : [];
            }
            ksort($answered[$way]);
        }

        return $answered;
    })(),
    // What the engine leaves open inside a phar, which a fork would share with it, once it has answered.
    'open-phars' => (static function () use ($engine, $file, $class, $method): array {
        $analysis = $engine->analyzeCallable(new CallableRef($file, $class, $method));

        return ['returns' => $analysis->toArray()['returns'], 'open' => PharReads::open()];
    })(),
    'analyze-repeat' => (static function () use ($engine, $ref, $file, $class, $argv): array {
        $other = new ActionRef($file, $class === '' ? null : $class, (string) ($argv[5] ?? ''));
        // Two closures in one routes file: `symbol()` is `file::{closure}` for both, so a memo keyed on
        // it would answer the second with the first's analysis.
        $closureA = new ActionRef($file, null, '{closure}', 10);
        $closureB = new ActionRef($file, null, '{closure}', 20);

        // Every analysis is held for the whole comparison: spl_object_id is reused once an object is
        // freed, so ids taken off temporaries would compare equal for two unrelated answers.
        $first = $engine->analyzeAction($ref);
        $second = $engine->analyzeAction($ref);
        $third = $engine->analyzeAction($other);
        $fromClosureA = $engine->analyzeAction($closureA);
        $fromClosureB = $engine->analyzeAction($closureB);

        return [
            'first' => $first->toArray(),
            'second' => $second->toArray(),
            'other' => $third->toArray(),
            'repeatIsMemoised' => spl_object_id($first) === spl_object_id($second),
            'otherIsSeparate' => spl_object_id($third) !== spl_object_id($first),
            'closureSymbolsCollide' => $closureA->symbol() === $closureB->symbol(),
            'closuresAreSeparate' => spl_object_id($fromClosureA) !== spl_object_id($fromClosureB),
        ];
    })(),
    'analyze-exactness' => (static function () use ($engine, $file, $class, $method, $narrowParam, $narrowType): array {
        $ref = new CallableRef($file, $class, $method, 0, $narrowParam, $narrowType);
        $analyses = [$engine->analyzeCallable($ref->exactly()), $engine->analyzeCallable($ref)];

        return ['isShared' => $analyses[0] === $analyses[1]];
    })(),
    'analyze-callable' => $engine->analyzeCallable(new CallableRef(
        $file,
        $class === '' ? null : $class,
        $method === '' ? null : $method,
        $line,
        $narrowParam,
        $narrowType,
        $narrowToEvery,
        $returnsExceptions,
        $narrowProperty,
        ($argv[8] ?? '') === 'exactly',
    ))->toArray(),
    // Two callables through one engine (shared per-callee memo) under the tiny bounds: the determinism
    // guard for the refiner's "only serve a memo entry a caller could have earned" rule.
    'refine-pair' => (static function () use ($engine, $app, $argv): array {
        $analyse = static fn (string $relPath, string $class, string $method): array => $engine->analyzeCallable(
            new CallableRef($app.'/'.$relPath, $class === '' ? null : $class, $method === '' ? null : $method),
        )->toArray();

        return [
            'first' => $analyse($argv[4] ?? '', $argv[5] ?? '', $argv[6] ?? ''),
            'second' => $analyse($argv[7] ?? '', $argv[8] ?? '', $argv[9] ?? ''),
        ];
    })(),
    'class-metadata' => $engine->classMetadata(new ClassRef($class))->toArray(),
    'trace-qb' => $qbHarvest(),
    // The replay layer's real-path parity: analyse the action first, so the controller's walk is recorded
    // by the METHOD harvest, then trace it twice off that recording. Every harvest here — and the one
    // trace-qb takes off a live pass in its own subprocess — must be the same harvest.
    'trace-qb-replay' => (static function () use ($engine, $ref, $qbHarvest, &$countedAdapters): array {
        $analysis = $engine->analyzeAction($ref);
        $first = $qbHarvest();
        $second = $qbHarvest();

        // How many live walks the action's own file cost across all three asks. One recorder shared by the
        // harvest and both traces makes it 1; a recorder per consumer makes it more.
        $adapter = $countedAdapters[0] ?? null;
        $passes = $adapter?->passes[$adapter->normalize($ref->file)] ?? null;

        return [
            'returns' => count($analysis->returns),
            'passes' => $passes,
            'first' => $first,
            'second' => $second,
        ];
    })(),
    // The same probe as trace-qb under mutated bounds, plus the files the walk reported: what a budget
    // or a depth one short of the chain stops recovering, and what it stops depending on.
    'trace-qb-bounds' => (static function () use ($engine, $ref): array {
        $probe = new QueryBuilderProbe;
        $report = $engine->trace($ref, $probe);

        return [
            'filters' => $probe->allowedFilters,
            'sorts' => $probe->allowedSorts,
            'default' => $probe->defaultSort,
            'terminals' => array_map(static fn (array $terminal): string => $terminal['terminal'], $probe->terminals),
            'dependencyFiles' => $report->dependencyFiles,
        ];
    })(),
    'trace-qb-enrich' => (static function () use ($engine, $ref): array {
        // The real trace visitor plus the real cast-recovery resolver, inside the host app's process
        // where its models/enums are autoloadable: an enum-cast column recovers to its emitted
        // enum-filter shape (backing values + case descriptions) end-to-end.
        $visitor = new QueryBuilderTraceVisitor;
        $report = $engine->trace($ref, $visitor);
        $dependencyFiles = $report->dependencyFiles;

        // What the extension does for a query class configured in its constructor: one more root each, same
        // visitor, action first, and every walk's files kept — those are what the extension records for the
        // fragment cache.
        QbBuilderRoots::trace($ref, $visitor, static function (ActionRef $root) use ($engine, $visitor, &$dependencyFiles): void {
            $dependencyFiles = [...$dependencyFiles, ...$engine->trace($root, $visitor)->dependencyFiles];
        });

        $facts = $visitor->facts;

        $resolver = new FilterColumnResolver;
        $scopes = new ScopeParameterResolver;
        $filters = array_map(static function (QbEntry $filter) use ($resolver, $scopes, $facts): array {
            $model = $facts->subjectModel;
            // Mirror the extension's per-kind typing: a resolved column (exact/callback) off the model
            // cast, a scope value parameter off its scope method — both against the real engine.
            $column = match (true) {
                // A project-factory filter carrying a backed-enum class-string types off it directly,
                // no model needed — the ListFilters-style recovery.
                $filter->factoryEnum !== null => FilterColumn::enum(
                    $filter->factoryEnum,
                    ($f = EnumReflection::file($filter->factoryEnum)) !== null ? [$f] : [],
                ),
                $model === null => null,
                $filter->kind === 'scope' => $scopes->resolve($model, $filter->name),
                in_array($filter->kind, ['exact', 'callback'], true) && $filter->typeColumn !== null => $resolver->resolve($model, $filter->typeColumn),
                // A non-enum project factory (boolean/uuid) types off its key column via the model cast.
                $filter->factoryClass !== null && $filter->typeColumn !== null => $resolver->resolve($model, $filter->typeColumn),
                default => null,
            };

            return [
                'name' => $filter->name,
                'kind' => $filter->kind,
                'factoryEnum' => $filter->factoryEnum,
                'factoryClass' => $filter->factoryClass,
                // A custom filter's class, which for the instance form (`new F`) only the typed `new`
                // expression at the call site can name.
                'filterClass' => $filter->filterClass,
                // The column the value types off — recovered from a factory argument, or from the AST of a
                // callback closure the engine folded out of a helper's body.
                'typeColumn' => $filter->typeColumn,
                'nullable' => $filter->nullable,
                // A `->default(…)` value, as the query it filters on would bind it.
                'hasDefault' => $filter->hasDefault,
                'default' => $filter->default,
                // The recovered leading comment — PHPStan's parser attributes it to the array item the
                // same way ParserFactory does, which is what makes it usable as an override description.
                'comment' => $filter->comment,
                'columnKind' => $column?->kind,
                'enum' => $column?->enum,
                'values' => $column?->enum !== null ? EnumReflection::values($column->enum) : [],
                'descriptions' => $column?->enum !== null ? EnumReflection::descriptions($column->enum)[0] : [],
                'dependencyBasenames' => array_map('basename', $column?->dependencyFiles ?? []),
                'scalarSchema' => $column?->scalarSchema,
            ];
        }, $facts->filters);

        // visitedBasenames is the cache-soundness check: a Query class reached only via the return-type
        // follow-beyond still lands in the trace's dependency files, so editing it invalidates.
        return [
            'subjectModel' => $facts->subjectModel,
            'filters' => $filters,
            'sorts' => array_map(static fn (QbEntry $s): string => $s->name, $facts->sorts),
            'sortKinds' => array_map(static fn (QbEntry $s): string => $s->kind, $facts->sorts),
            'includes' => array_map(static fn (QbEntry $i): string => $i->name, $facts->includes),
            'defaultSorts' => $facts->defaultSorts,
            // The degradation half: an entry the engine could not fold is a named diagnostic, so a test can
            // pin recovery AND the absence of it.
            'unresolved' => $facts->unresolved,
            'paginates' => $facts->paginates,
            'paginationTerminal' => $facts->paginationTerminal,
            // The page-size key the trace followed the request into a callee to find, and the default that
            // read was written with — both null for a chain whose size is fixed at the call site.
            'pageSizeKey' => $facts->pageSize?->key,
            'pageSizeDefault' => $facts->pageSize?->default,
            'visitedBasenames' => array_map('basename', $dependencyFiles),
            'dependencyFiles' => $dependencyFiles,
            // Files the visitor read by reflection, beyond the walk's own.
            'visitorDependencyBasenames' => array_map('basename', $visitor->dependencyFiles()),
        ];
    })(),
    'trace-rules' => (static function () use ($engine, $ref): array {
        // RulesMethodVisitor recovers a rules() method's returned array with AST-level constant folding
        // so Rule::enum(...) descriptors survive. Returns each field's rule names + params, the fields
        // that are present but unrecoverable, the ones that recovered minus a constraint they widened or
        // a rule they could not read, and the ones given up for a rule whose content is unknown.
        $visitor = new RulesMethodVisitor;
        $engine->trace($ref, $visitor);

        $fields = [];
        foreach ($visitor->ruleSet()->fields as $field => $rules) {
            $fields[$field] = array_map(static fn ($rule): array => [
                'name' => $rule->name,
                'parameters' => $rule->parameters,
                'note' => $rule->note,
            ], $rules);
        }

        return [
            'fields' => $fields,
            'unrecoverable' => $visitor->unrecoverableFields(),
            'widened' => $visitor->widenedFields(),
            'unread' => $visitor->unreadRules(),
            'opaque' => $visitor->opaqueFields(),
        ];
    })(),
    'trace-inline-rules' => (static function () use ($engine, $ref): array {
        // InlineRulesVisitor traces the controller action, so the engine's bounded descent has to reach
        // a `Validator::make($data, [...])` call inside a Queries class one hop away and recover its
        // rule array — the modular GET-params validation pattern.
        // A rule class something explains is kept, with the arguments read off its `new`.
        $explained = $GLOBALS['argv'][5] ?? null;
        $visitor = new InlineRulesVisitor(new ConstValueToRules(new CustomRuleReader(static fn (string $class): bool => $class === $explained)));
        $engine->trace($ref, $visitor);

        $fields = [];
        foreach ($visitor->ruleSet()->fields as $field => $rules) {
            $fields[$field] = array_map(static fn ($rule): array => [
                'name' => $rule->name,
                'parameters' => $rule->parameters,
                'note' => $rule->note,
                ...($rule->arguments === [] ? [] : ['arguments' => $rule->arguments]),
            ], $rules);
        }

        return [
            'fields' => $fields,
            'unrecoverable' => $visitor->unrecoverableFields(),
            'widened' => $visitor->widenedFields(),
        ];
    })(),
    'trace-json-api-paginate' => (static function () use ($engine, $ref): array {
        // The shared PaginationTerminalVisitor recovers the jsonPaginate terminal + its outermost
        // int args (jsonPaginate(?maxResults, ?defaultSize)) on the real engine.
        $visitor = new PaginationTerminalVisitor(['jsonPaginate' => 'length']);
        $engine->trace($ref, $visitor);

        return [
            'paginates' => $visitor->paginates,
            'maxResults' => $visitor->intArg(0) ?? $visitor->intArg('maxResults'),
            'defaultSize' => $visitor->intArg(1) ?? $visitor->intArg('defaultSize'),
        ];
    })(),
    'trace-pagination-terminal' => (static function () use ($engine, $ref): array {
        // The shared visitor detects paginate/simplePaginate/cursorPaginate on a real builder receiver
        // at chain depth.
        $visitor = new PaginationTerminalVisitor([
            'paginate' => 'length',
            'simplePaginate' => 'simple',
            'cursorPaginate' => 'cursor',
        ]);
        $engine->trace($ref, $visitor);

        // `pageName` is the third argument of all three signatures — the key the endpoint really reads.
        // `pageSizeKey` is the other half: the key the SIZE argument was followed back to a request read
        // for, which is a call-graph fact rather than an argument of this call.
        return [
            'paginates' => $visitor->paginates,
            'kind' => $visitor->kind,
            'terminal' => $visitor->terminal,
            'pageName' => $visitor->stringArg(2) ?? $visitor->stringArg('pageName'),
            'pageSizeKey' => $visitor->pageSize()?->key,
            'pageSizeDefault' => $visitor->pageSize()?->default,
        ];
    })(),
    // One engine, a closure route's action at each line — how a routes file of them is analysed in a build.
    'analyze-closures' => (static function () use ($engine, $file, $method): array {
        $analyses = [];
        foreach (explode(',', $method) as $at) {
            $analyses[$at] = $engine->analyzeAction(new ActionRef($file, null, '{closure}', (int) $at))->toArray();
        }

        return $analyses;
    })(),
    'trace-closure' => (static function () use ($engine, $file, $line): array {
        // The closure-by-line trace — how a closure route's action is walked — hands each return
        // expression to the visitor with a live scope, for both the arrow-function and full-closure
        // shapes.
        $probe = new ClosureReturnProbe;
        $engine->trace(new ActionRef($file, null, '{closure}', $line), $probe);

        return ['returns' => $probe->returns];
    })(),
    'trace-file-responses' => (static function () use ($engine, $ref): array {
        // FileResponseVisitor reads what a download/stream/event-stream call proves — the half the
        // return type cannot carry.
        $visitor = new FileResponseVisitor;
        $engine->trace($ref, $visitor);

        return ['calls' => array_map(static fn (FileResponseCall $call): array => [
            'responseClass' => $call->responseClass,
            'mediaType' => $call->mediaType,
            'schema' => $call->schema,
            'disposition' => $call->disposition,
            'filename' => $call->filename,
        ], $visitor->calls)];
    })(),
    'request-headers' => (static function () use ($engine, $ref, $argv): array {
        // The whole producer over the real engine: the action's trace descending into the FormRequest
        // method it calls, and the framework-run FormRequest methods traced as roots of their own.
        $context = new RouteContext(
            route: new RouteDescriptor(['POST'], '/api/orders'),
            actionRef: $ref,
            attributes: new AttributeSet,
            engine: $engine,
            document: new DocumentConfig('default', []),
            formRequestClass: ($argv[5] ?? '') === '' ? null : $argv[5],
        );
        $operation = new OperationDraft;
        (new RequestHeadersExtension)->handle($operation, $context);

        $headers = [];
        foreach ($operation->parameterKeys() as $key) {
            $name = substr($key, strlen('header:'));
            $parameter = $operation->parameter('header', $name);
            $headers[$name] = [
                'required' => $parameter->resolvedField('required'),
                'type' => $parameter->schema()->resolvedField('type'),
            ];
        }

        return ['headers' => $headers, 'files' => array_map('basename', $context->dependencyFiles())];
    })(),
    'trace-created-resource' => (static function () use ($engine, $ref, $argv): array {
        // The whole producer over the real engine: a 200 as inference leaves it, and the statuses it becomes.
        $context = new RouteContext(
            route: new RouteDescriptor([$argv[5] ?? 'POST'], '/api/shipments/{shipment}'),
            actionRef: $ref,
            attributes: new AttributeSet,
            engine: $engine,
            document: new DocumentConfig('default', []),
            pathParameters: ['shipment'],
        );
        $operation = new OperationDraft;
        $operation->answer('200', static fn (): null => null);
        (new CreatedResourceResponsesExtension)->handle($operation, $context);

        return [
            'statuses' => array_values(array_filter([200, 201], static fn (int $status): bool => $operation->hasResponse((string) $status))),
            'files' => array_map('basename', $context->dependencyFiles()),
        ];
    })(),
    'trace-resource-models' => (static function () use ($engine, $ref, $argv): array {
        // ResourceModelVisitor types what each construction of a resource is handed — which model a
        // response link reads the resource's columns off.
        $visitor = new ResourceModelVisitor;
        $engine->trace($ref, $visitor);

        return ['model' => $visitor->modelOf($argv[5] ?? ''), 'wrapped' => $visitor->wrappedModel($argv[5] ?? '')];
    })(),
    'trace-data-sources' => (static function () use ($engine, $ref, $argv): array {
        // DataSourceVisitor types what each construction of a Data class is built from — which model's
        // columns a response link reads the Data body's properties off.
        $visitor = new DataSourceVisitor;
        $engine->trace($ref, $visitor);
        $constructions = $visitor->constructionsOf($argv[5] ?? '');

        return ['constructions' => $constructions === null ? null : array_map(
            static fn (DataConstruction $built): array => ['kind' => $built->kind, 'model' => $built->model, 'sources' => $built->sources],
            $constructions,
        )];
    })(),
    'trace-wrapped-collection' => (static function () use ($engine, $ref, $argv): array {
        // WrappedCollectionVisitor types what each construction of the collection is handed — the proof a
        // list is sent unpaginated.
        $visitor = new WrappedCollectionVisitor($argv[5] ?? '');
        $engine->trace($ref, $visitor);

        return ['plain' => $visitor->wrapsPlainList()];
    })(),
    'data-response-status' => (static function () use ($engine, $class): array {
        // The whole adapter-side resolver over the real engine, once per route and per Data class: a
        // name-conditional calculateResponseStatus() override folds to `200|201` from the return type, and
        // the route's own name settles which of the two THIS operation publishes. Without that, every one
        // of them publishes both. Several classes in one invocation because a PHPStan container costs
        // more to boot than every analysis behind it.
        $resolver = new DataResponseStatus;

        $routes = [
            'things.store' => new RouteDescriptor(['POST'], '/api/things', 'things.store'),
            'things.publish' => new RouteDescriptor(['POST'], '/api/things/publish', 'things.publish'),
            'things.show' => new RouteDescriptor(['GET'], '/api/things/{thing}', 'things.show'),
            'unnamed' => new RouteDescriptor(['GET'], '/api/things', null),
        ];

        $statuses = [];
        $diagnostics = [];
        foreach (explode(',', $class) as $fqcn) {
            $statuses[$fqcn] = [];
            $diagnostics[$fqcn] = [];

            foreach ($routes as $key => $descriptor) {
                $context = new RouteContext(
                    route: $descriptor,
                    actionRef: new ActionRef('', 'App\\Http\\Controllers\\ThingController', 'show'),
                    attributes: new AttributeSet,
                    engine: $engine,
                    document: new DocumentConfig('default', []),
                );

                $statuses[$fqcn][$key] = $resolver->resolveStatuses($context, $fqcn);
                $diagnostics[$fqcn] = [...$diagnostics[$fqcn], ...array_map(
                    static fn ($diagnostic): string => $diagnostic->code,
                    $context->components->diagnostics(),
                )];
                // The fold's cache input: the file the override was READ from has to be a dependency, or a
                // warm build serves a status the edited class no longer answers.
                $statuses[$fqcn][$key.'.files'] = array_map('basename', $context->dependencyFiles());
            }
        }

        return ['statuses' => $statuses, 'diagnostics' => $diagnostics];
    })(),
    default => ['error' => 'unknown mode: '.$mode],
};

fwrite(STDOUT, "\n@@RESULT@@".json_encode($result, JSON_THROW_ON_ERROR)."\n");
