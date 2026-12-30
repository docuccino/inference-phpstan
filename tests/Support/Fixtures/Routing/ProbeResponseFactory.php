<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Routing;

use Illuminate\Routing\ResponseFactory;

/** A response factory an application binds in place of Laravel's, sending 303 where no status is passed. */
class ProbeResponseFactory extends ResponseFactory
{
    public function redirectTo($path, $status = 303, $headers = [], $secure = null)
    {
        return parent::redirectTo($path, $status, $headers, $secure);
    }
}
