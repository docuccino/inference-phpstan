<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Routing;

use Illuminate\Routing\Redirector;

/** A redirector an application binds in place of Laravel's, sending 303 where no status is passed. */
class ProbeRedirector extends Redirector
{
    public function to($path, $status = 303, $headers = [], $secure = null)
    {
        return parent::to($path, $status, $headers, $secure);
    }
}
