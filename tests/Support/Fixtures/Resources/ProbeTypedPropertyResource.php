<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/** Names its model on the property the framework keeps it in. */
class ProbeTypedPropertyResource extends JsonResource
{
    /** @var ProbeAuthor */
    public $resource;
}
