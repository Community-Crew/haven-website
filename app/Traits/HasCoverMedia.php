<?php

namespace App\Traits;

use App\Models\Media;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * A model's "cover image" is the Media file linked to it in its cover
 * collection (see HasMedia). The same file can be the cover of any number
 * of records - MediaCoverPicker reads/writes this link.
 */
trait HasCoverMedia
{
    use HasMedia;

    public function coverMedia(?string $collection = null): ?Media
    {
        return $this->mediaCollection($collection ?? $this->getCoverMediaCollection())->first();
    }

    public function getCoverMediaCollection(): string
    {
        return $this->coverMediaCollection ?? $this->getTable().'-cover';
    }

    protected function imageUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->coverMedia()?->url,
        );
    }
}
