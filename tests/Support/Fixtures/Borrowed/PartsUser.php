<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed;

use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Items\HasParts;

/** Only ever reflected. */
class PartsUser
{
    use HasParts;

    /** @var list<Part> */
    public array $own = [];
}
