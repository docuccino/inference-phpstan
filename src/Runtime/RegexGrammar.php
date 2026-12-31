<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Runtime;

use PHPStan\DependencyInjection\Container;
use PHPStan\Type\Regex\RegexGroupParser;
use Throwable;

/**
 * The grammar PHPStan reads regular expressions by, loaded as the engine boots and its file closed again. Up to
 * 2.3.2 PHPStan loads it from inside its phar at the first pattern it meets and never closes it, and PHP keeps
 * a phar open for as long as any file in it is: a build that forked after that would share one read position
 * with its workers, and each would load the bytes another had asked for. From 2.3.3 there is no such file.
 *
 * @internal
 */
final class RegexGrammar
{
    /** The register of open files of the library PHPStan reads the grammar with; absent where it has none. */
    private const string REGISTER = 'Hoa\Stream\Stream';

    public static function load(Container $container): void
    {
        try {
            // Kept in a static, so no pattern read later opens it again.
            // @phpstan-ignore phpstanApi.classConstant, phpstanApi.method (not BC-promised: AnalyserDriftTest)
            $container->getByType(RegexGroupParser::class)->parseGroups('/a/');
            self::close(self::REGISTER);
        } catch (Throwable) {
            // A build with a phar still open doesn't fork (BuildWorkers).
        }
    }

    private static function close(string $register): void
    {
        $handler = [$register, 'getStreamHandler'];
        if (! is_callable($handler)) {
            return;
        }

        foreach (get_resources('stream') as $stream) {
            $uri = stream_get_meta_data($stream)['uri'] ?? '';
            $open = str_starts_with($uri, 'phar://') ? $handler($uri) : null;
            if (is_object($open) && method_exists($open, 'close')) {
                // Not fclose(): the library closes what is still in its register as the process ends.
                $open->close();
            }
        }
    }
}
