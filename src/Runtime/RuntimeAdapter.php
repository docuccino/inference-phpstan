<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Runtime;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Type;

/**
 * The single seam onto PHPStan's non-BC-covered plumbing (`ContainerFactory`, `NodeScopeResolver`, the
 * parser router, `FileHelper`), with one implementation per supported PHPStan minor. The BC-stable surfaces
 * — `Scope`, `Type`, throw points, dynamic-return-type extensions — are used directly by the translator,
 * throw analyzer and tracer, not confined here.
 *
 * Upward, an adapter speaks only `PhpParser\Node`, `Scope` and `ReflectionProvider`, all BC-promised, so a
 * new minor means revisiting booting, parser priming and file walking and nothing else.
 *
 * @internal
 */
interface RuntimeAdapter
{
    /**
     * Build the container, run Larastan's bootstrap files (which boot the host app), and prime the project's
     * sources. Idempotent.
     *
     * @throws BootFailedException when the container or Larastan bootstrap fails
     */
    public function boot(): void;

    /**
     * Add files to the analysed set on BOTH the `NodeScopeResolver` and the `pathRoutingParser`, additively.
     * PHPStan strips unprimed bodies — a file missing from the parser router's set goes to `CleaningParser`
     * and its returns and throw points vanish silently — so prime every file, entry action or descent
     * target, before its first parse.
     *
     * @param  list<string>  $files  raw (un-normalised) paths
     */
    public function prime(array $files): void;

    /**
     * Parse a file and drive `NodeScopeResolver::processNodes` over it, calling
     * `$callback(PhpParser\Node $node, PHPStan\Analyser\Scope $scope): void` per node. Primes the file first.
     */
    public function processFile(string $file, callable $callback): void;

    /**
     * A file's name-resolved statements, as the analyser parsed them where it has; none for a file that cannot
     * be read or parsed. Adds nothing to the analysed set.
     *
     * @return array<Node\Stmt>
     */
    public function statements(string $file): array;

    /**
     * How many files the analysed set holds. Grow-only, so the size identifies the set — which is what lets a
     * cached walk tell whether the analysis has learned anything since: PHPStan gates trait inlining on this
     * set, so a file primed after a walk makes a later pass over the same file richer than the recorded one.
     */
    public function analysedFileCount(): int;

    /** Normalise a path exactly the way PHPStan's parser router does. */
    public function normalize(string $file): string;

    /**
     * Make a scope safe to query after its walk has finished. The scope handed to a `processFile` callback is
     * the walk's own, and what it costs to keep has moved within one minor: PHPStan 2.2.0–2.2.9 resolve
     * expressions by suspending a fiber, so retaining one (as harvesting a `MethodReturnStatementsNode` does)
     * and calling `getType()` later throws "Cannot suspend outside of a fiber"; 2.2.10 dropped fibers for a
     * callback scope that answers a retained ask on its own. Call this on any scope that outlives the callback
     * that produced it and the adapter does whichever its analyser needs — on 2.2.10+ that is nothing.
     */
    public function stableScope(Scope $scope): Scope;

    /**
     * A stabilised scope in which `$expr` is known to hold `$type`, as an assignment to it would leave it:
     * every expression read through it is typed from that, so a body can be read for one call to it.
     */
    public function holding(Scope $scope, Expr $expr, Type $type): Scope;

    /** The container's reflection provider (autoloader-backed, lazy). */
    public function reflectionProvider(): ReflectionProvider;
}
