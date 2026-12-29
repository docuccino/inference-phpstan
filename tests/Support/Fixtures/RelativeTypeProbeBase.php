<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures;

/** @see RelativeTypeProbe, which inherits these: `self` written here still means this class. */
class RelativeTypeProbeBase
{
    public ?self $inherited = null;

    /** @var list<self> */
    public array $inheritedSelves = [];
}
