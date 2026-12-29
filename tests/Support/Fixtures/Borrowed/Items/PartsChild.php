<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\Items;

use Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Borrowed\PartsUser;

/** Inherits what its parent took from the trait. */
final class PartsChild extends PartsUser {}
