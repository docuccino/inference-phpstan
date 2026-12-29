<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures;

/**
 * Members typed with a word that names a class only by where it is written. Only ever reflected.
 *
 * @property self $magic
 */
final class RelativeTypeProbe extends RelativeTypeProbeBase
{
    use RelativeTypeProbeTrait;

    public self $native;

    public ?self $nullable = null;

    /** @var list<self> */
    public array $selves = [];

    /** @var array<string, static> */
    public array $statics = [];

    /** @var list<parent> */
    public array $parents = [];
}
