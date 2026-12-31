<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Tests\Support\Fixtures\Resources;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $title
 * @property string|null $note
 * @property-read ProbeAuthor|null $author
 * @property-read Collection<int, ProbeAuthor> $editors
 * @property-read Model $subject
 */
class ProbePost extends Model
{
    /** @return BelongsTo<ProbeAuthor, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(ProbeAuthor::class);
    }
}
