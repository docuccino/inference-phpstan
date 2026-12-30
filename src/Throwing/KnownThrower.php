<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Throwing;

/**
 * One {@see KnownThrowers} entry: the exception a Laravel-semantic callee raises, plus how to get its HTTP
 * status — a fixed value, or by folding a positional argument (`abort($status)` is arg 0,
 * `abort_if($cond, $status)` is arg 1).
 *
 * @internal
 */
final readonly class KnownThrower
{
    /** @param  array<int, string>  $byStatus  the statuses thrown as a class of their own */
    private function __construct(
        public string $exceptionFqcn,
        public ?int $fixedStatus,
        public ?int $statusArgIndex,
        private array $byStatus = [],
    ) {}

    public static function withStatus(string $exceptionFqcn, int $status): self
    {
        return new self($exceptionFqcn, $status, null);
    }

    /** @param  array<int, string>  $byStatus */
    public static function withStatusFromArg(string $exceptionFqcn, int $argIndex, array $byStatus = []): self
    {
        return new self($exceptionFqcn, null, $argIndex, $byStatus);
    }

    /** The class it really throws at a status, or `$exceptionFqcn` where the status is not read. */
    public function thrownAt(?int $status): string
    {
        return $status === null ? $this->exceptionFqcn : $this->byStatus[$status] ?? $this->exceptionFqcn;
    }

    public function foldsStatusFromArgument(): bool
    {
        return $this->statusArgIndex !== null;
    }
}
