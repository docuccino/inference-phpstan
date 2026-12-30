<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Support;

use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Inference\PhpStan\Runtime\RuntimeAdapter;
use PhpParser\Node;
use Throwable;

/**
 * The files that write the class constants and enum cases an analysis can have read a value from: whatever a
 * file it read names, wherever in it, and whatever those constants are written as in turn. PHPStan folds a
 * constant through a local, a second constant or a body's member without saying where it was written, so
 * this names every one rather than the ones that decided something.
 *
 * Named holds each class and constant, and whether a trait's own `self` named it.
 *
 * @phpstan-type Named array<string, array{string, string, bool}>
 *
 * @internal
 */
final class ConstantFiles
{
    /** @var array<string, array{named: Named, written: array<string, Named>}> file → the constants it names, and those each one it writes does */
    private array $read = [];

    /** @var array<string, array<string, true>> file → the files writing the constants it names */
    private array $ofFile = [];

    /** @var array<string, array<string, true>> `class::constant` → the files writing it */
    private array $ofConstant = [];

    public function __construct(
        private readonly RuntimeAdapter $adapter,
        private readonly ProjectFilter $project,
    ) {}

    /**
     * @param  list<string>  $files
     * @return list<string> `$files`, and the application's own files the constants they name are written in
     */
    public function with(array $files): array
    {
        $all = array_fill_keys($files, true);
        foreach (array_keys($all) as $file) {
            if ($this->project->isProjectFile($file)) {
                $all += $this->ofFile[$file] ??= $this->writing($this->read($file)['named']);
            }
        }

        return array_keys($all);
    }

    /**
     * @param  Named  $constants
     * @param  string|null  $user  the class a trait's constant was read off, which its `self` is
     * @return array<string, true>
     */
    private function writing(array $constants, ?string $user = null): array
    {
        $files = [];
        foreach ($constants as [$class, $constant, $inTrait]) {
            $class = $inTrait ? $user ?? $class : $class;
            $key = $class.'::'.$constant;
            if (! isset($this->ofConstant[$key])) {
                $this->ofConstant[$key] = []; // one written as itself would never end
                $this->ofConstant[$key] = $this->writingOne($class, $constant);
            }
            $files += $this->ofConstant[$key];
        }

        return $files;
    }

    /** @return array<string, true> */
    private function writingOne(string $class, string $constant): array
    {
        try {
            $named = $this->adapter->reflectionProvider()->getClass($class);
            $declaring = $named->getConstant($constant)->getDeclaringClass();
            $candidates = DeclarationFiles::forClass($named->getNativeReflection());
            if ($declaring->isInterface()) {
                foreach ($named->getNativeReflection()->getInterfaces() as $interface) {
                    $candidates[] = (string) $interface->getFileName();
                }
            }
        } catch (Throwable) {
            return []; // a class or constant that is not there
        }

        // The files before the one writing it count too: the constant written there would be the one read. An
        // interface's place is not known, so all of them do.
        $files = [];
        $written = null;
        foreach (array_filter($candidates, $this->project->isProjectFile(...)) as $file) {
            $files[$file] = true;
            $written ??= $this->read($file)['written'][$constant] ?? null;
            if ($written !== null && ! $declaring->isInterface()) {
                break;
            }
        }

        return $files + $this->writing($written ?? [], $declaring->getName());
    }

    /** @return array{named: Named, written: array<string, Named>} */
    private function read(string $file): array
    {
        if (! isset($this->read[$file])) {
            $this->read[$file] = ['named' => [], 'written' => []];
            $this->collect($this->adapter->statements($file), $file, null, null);
        }

        return $this->read[$file];
    }

    /** @param  array<mixed>  $nodes */
    private function collect(array $nodes, string $file, ?Node\Stmt\ClassLike $class, ?string $writing): void
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $this->collect($node, $file, $class, $writing);
            }
            if (! $node instanceof Node) {
                continue;
            }

            $in = $writing;
            if ($node instanceof Node\Const_ || $node instanceof Node\Stmt\EnumCase) {
                $in = $node->name->toString();
                $this->read[$file]['written'][$in] ??= [];
            } elseif ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier && $node->name->toLowerString() !== 'class') {
                $name = self::classNamed($node->class, $class);
                if ($name !== null) {
                    $constant = [$name, $node->name->toString(), $class instanceof Node\Stmt\Trait_ && $node->class->isSpecialClassName()];
                    $this->read[$file]['named'][$name.'::'.$constant[1]] = $constant;
                    if ($writing !== null) {
                        $this->read[$file]['written'][$writing][$name.'::'.$constant[1]] = $constant;
                    }
                }
            }

            $children = [];
            foreach ($node->getSubNodeNames() as $child) {
                $children[] = $node->$child;
            }
            $this->collect($children, $file, $node instanceof Node\Stmt\ClassLike ? $node : $class, $in);
        }
    }

    private static function classNamed(Node\Name $name, ?Node\Stmt\ClassLike $class): ?string
    {
        return match (true) {
            ! $name->isSpecialClassName() => $name->toString(),
            $name->toLowerString() !== 'parent' => $class?->namespacedName?->toString(),
            default => $class instanceof Node\Stmt\Class_ ? $class->extends?->toString() : null,
        };
    }
}
