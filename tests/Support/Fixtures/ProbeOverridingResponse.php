<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures;

use Illuminate\Http\JsonResponse;

/** Writes one of the framework's fluent setters over, and leaves the others. */
final class ProbeOverridingResponse extends JsonResponse
{
    public function setStatusCode(int $code, ?string $text = null): static
    {
        return parent::setStatusCode($code === 202 ? 200 : $code, $text);
    }
}
