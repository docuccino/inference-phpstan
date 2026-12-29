<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed;

/** A same-named class beside the user of the trait, which reading the wrong file would pick. */
final class Part {}
