<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Items;

/** Reached only through another trait. */
trait InnerTrait
{
    /** @var list<Part> */
    public array $inner = [];
}
