<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support;

use Composer\Autoload\ClassLoader;
use Docuccino\Inference\PhpStan\Extensions\ConditionalAttributeReturnTypeExtension;
use Docuccino\Inference\PhpStan\Extensions\WrappedAttributeReturnTypeExtension;
use Docuccino\Inference\PhpStan\Runtime\PhpDocParserCopy;
use Illuminate\Filesystem\Filesystem;
use PhpParser\Node;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\ReflectionProviderStaticAccessor;
use ReflectionProperty;
use RuntimeException;

/**
 * PHPStan's own types and reflection for a snippet, in this process: its bare container over the framework and
 * the probes beside this file, with no Larastan and so no application booted. For a reader whose answer is
 * PHPStan's as much as its own; what the engine makes of an application is the fixture group's.
 */
final class RealScope
{
    private static ?Container $container = null;

    /**
     * What `$ask` says of each expression a snippet returns, in the order they are written, at the scope there.
     *
     * @template T
     *
     * @param  string  $code  a file's code after `<?php`
     * @param  callable(Node\Expr, Scope, ReflectionProvider): T  $ask
     * @return non-empty-list<T>
     */
    public static function returned(string $code, callable $ask): array
    {
        $file = tempnam(sys_get_temp_dir(), 'docuccino-scope');
        file_put_contents($file, '<?php '.$code);

        // A booted container leaves itself behind for every type compared in this process, and the tests that
        // stand one in, or do without, are not to find it.
        $accessor = new ReflectionProperty(ReflectionProviderStaticAccessor::class, 'instance');
        $previous = $accessor->getValue();
        // PHPStan silences the misses of its own cache, which are no warnings of the test's.
        $reported = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$reported): bool {
            return (error_reporting() & $level) === 0 || ($reported !== null && $reported($level, $message, $file, $line) !== false);
        });
        try {
            $container = self::$container ??= self::boot();
            $reflection = $container->getByType(ReflectionProvider::class);
            ReflectionProviderStaticAccessor::registerInstance($reflection);

            // A file not named to both is parsed without its bodies, or walked without them.
            $resolver = $container->getByType(NodeScopeResolver::class);
            $resolver->setAnalysedFiles([$file]);
            $container->getService('pathRoutingParser')->setAnalysedFiles([$file]);

            $answers = [];
            $resolver->processNodes(
                $container->getService('defaultAnalysisParser')->parseFile($file),
                $container->getByType(ScopeFactory::class)->create(ScopeContext::create($file)),
                static function (Node $node, Scope $scope) use ($ask, $reflection, &$answers): void {
                    if ($node instanceof Node\Stmt\Return_ && $node->expr !== null) {
                        $answers[] = $ask($node->expr, $scope->toMutatingScope(), $reflection);
                    }
                },
            );
        } finally {
            restore_error_handler();
            $accessor->setValue(null, $previous);
            unlink($file);
            // PHPStan's own autoloader names itself first, and composer then answers for the packages PHPStan
            // bundles. Registering again leaves it where it loads classes and names it last.
            foreach (ClassLoader::getRegisteredLoaders() as $directory => $loader) {
                if (str_starts_with($directory, 'phar://')) {
                    $loader->register();
                }
            }
        }

        return $answers === [] ? throw new RuntimeException('the snippet returns nothing: '.$code) : $answers;
    }

    /** The container itself, for what is handed one. */
    public static function container(): Container
    {
        return self::$container ??= self::boot();
    }

    private static function boot(): Container
    {
        $directory = sys_get_temp_dir().'/docuccino-real-scope-'.getmypid();
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory);
        register_shutdown_function(static fn (): bool => $files->deleteDirectory($directory));

        $stubs = glob(dirname(__DIR__, 2).'/stubs/*.stub') ?: [];
        $services = '';
        foreach ([
            ConditionalAttributeReturnTypeExtension::class => 'phpstan.broker.dynamicMethodReturnTypeExtension, phpstan.broker.dynamicStaticMethodReturnTypeExtension',
            WrappedAttributeReturnTypeExtension::class => 'phpstan.broker.dynamicStaticMethodReturnTypeExtension',
        ] as $extension => $tags) {
            $services .= "    -\n        class: {$extension}\n        tags: [{$tags}]\n";
        }
        file_put_contents($directory.'/scope.neon', "parameters:\n    level: 9\n    tmpDir: '{$directory}'\n    stubFiles:\n"
            .implode('', array_map(static fn (string $stub): string => "        - '{$stub}'\n", $stubs))
            ."services:\n".$services);

        PhpDocParserCopy::complete();
        $root = dirname(__DIR__, 4);

        return (new ContainerFactory($root))->create($directory, [$directory.'/scope.neon'], [__DIR__.'/Fixtures'], [$root]);
    }
}
