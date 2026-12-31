<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures;

use Vendor\Absent\Probe;

/** Loading it throws, since its parent comes from a package that is not installed. */
final class UninstalledProbe extends Probe {}
