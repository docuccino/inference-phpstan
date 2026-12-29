<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Items;

/** Lives beside {@see Part}, and is used from a namespace holding another. */
trait HasParts
{
    use InnerTrait;

    /** @var list<Part> */
    public array $parts = [];

    /** @param  list<Part>  $promoted */
    public function __construct(public array $promoted = []) {}
}
