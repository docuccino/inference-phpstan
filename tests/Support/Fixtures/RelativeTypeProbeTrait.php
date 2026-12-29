<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures;

/** A trait is no type of its own, so `self` written here means whichever class uses it. */
trait RelativeTypeProbeTrait
{
    public ?self $borrowed = null;

    /** @var list<self> */
    public array $borrowedSelves = [];
}
