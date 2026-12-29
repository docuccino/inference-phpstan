<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed;

use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Items\HasParts;

/** Documents, in a constructor of its own, a property its trait promotes too. */
final class OwnConstructor
{
    use HasParts;

    /** @param  list<Part>  $promoted */
    public function __construct(public array $promoted = []) {}
}
