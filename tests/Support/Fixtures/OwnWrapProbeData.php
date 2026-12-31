<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures;

use Spatie\LaravelData\Data;

/** Writes wrapping and adding over, so neither need do what the package's own does. */
final class OwnWrapProbeData extends Data
{
    public const KEY = 'probe';

    public function __construct(
        public string $id,
    ) {}

    public function wrap(string $key): static
    {
        return $this;
    }

    public function additional(array $additional): static
    {
        return $this;
    }

    public function touched(): static
    {
        return $this;
    }
}
