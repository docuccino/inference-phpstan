<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support;

use PHPStan\Type\Type;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/** Reads of the phar PHPStan runs from: what is open in it, and whether what is read is what it holds. */
final class PharReads
{
    /** @return list<string> the files of any phar this process has open */
    public static function open(): array
    {
        $uris = array_map(static fn (mixed $stream): string => stream_get_meta_data($stream)['uri'] ?? '', get_resources('stream'));

        return array_values(array_filter($uris, static fn (string $uri): bool => str_starts_with($uri, 'phar://')));
    }

    /** @return non-empty-list<string> enough of PHPStan's own classes for processes reading them to meet */
    public static function files(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname((string) (new ReflectionClass(Type::class))->getFileName()))) as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return array_slice($files, 0, 240);
    }

    /**
     * @param  list<string>  $files
     * @return array<string, string>
     */
    public static function sums(array $files): array
    {
        $sums = [];
        foreach ($files as $file) {
            $sums[$file] = md5((string) @file_get_contents($file));
        }

        return $sums;
    }
}
