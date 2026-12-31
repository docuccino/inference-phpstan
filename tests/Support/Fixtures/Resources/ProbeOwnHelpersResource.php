<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources;

use Illuminate\Http\Resources\MissingValue;

/** Writes helpers of the framework's over: one says what it gives, the others do not. */
class ProbeOwnHelpersResource extends ProbePostResource
{
    public function whenCounted($relationship, $value = null, $default = null): int
    {
        return 0;
    }

    public static function make(...$parameters)
    {
        return new static($parameters);
    }

    protected function whenLoaded($relationship, $value = null, $default = new MissingValue)
    {
        return parent::whenLoaded($relationship);
    }

    protected function mergeWhen($condition, $value, $default = new MissingValue)
    {
        return parent::mergeWhen(! $condition, $value);
    }
}
