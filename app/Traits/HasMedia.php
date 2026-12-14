<?php

namespace App\Traits;

use App\Models\Media;
use App\Models\Mediable;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Media files are linked to records through the `mediables` pivot, so the
 * same file can be used by many records (and by one record in several
 * roles). The pivot's `collection` is the role - a cover, a gallery, rich-
 * text attachments - and `position` orders files within it.
 *
 * Removing a link never deletes the file itself: once nothing links to it
 * any more, app:cleanup-unused-media removes it after a grace period. To
 * give every unlinked file that full grace period, anything that removes
 * links goes through here and touches the affected Media rows.
 */
trait HasMedia
{
    protected static function bootHasMedia(): void
    {
        static::deleted(function ($model) {
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            $model->detachAllMedia();
        });
    }

    public function media(): MorphToMany
    {
        return $this->morphToMany(Media::class, 'mediable', 'mediables')
            ->using(Mediable::class)
            ->withPivot(['id', 'collection', 'position'])
            ->withTimestamps();
    }

    /**
     * The files linked to this record in one role, in order. Attaching
     * through this relation stamps the pivot with that collection.
     */
    public function mediaCollection(string $collection): MorphToMany
    {
        return $this->media()
            ->withPivotValue('collection', $collection)
            ->orderByPivot('position')
            ->orderBy('mediables.id');
    }

    /**
     * Make $mediaIds (in that order) exactly the files in this collection.
     *
     * @param  iterable<int, int>  $mediaIds
     */
    public function syncMediaCollection(string $collection, iterable $mediaIds): void
    {
        $ordered = [];

        foreach (array_values(collect($mediaIds)->unique()->all()) as $position => $id) {
            $ordered[$id] = ['position' => $position];
        }

        $changes = $this->mediaCollection($collection)->sync($ordered);

        Media::touchAfterUnlinking($changes['detached']);
    }

    /**
     * Add files to this collection without touching ones already in it.
     *
     * @param  iterable<int, int>  $mediaIds
     */
    public function attachToMediaCollection(string $collection, iterable $mediaIds): void
    {
        $existing = $this->mediaCollection($collection)->pluck('media.id');
        $next = (int) $this->mediaCollection($collection)->max('mediables.position') + ($existing->isEmpty() ? 0 : 1);

        $attach = [];

        foreach (collect($mediaIds)->unique()->diff($existing) as $id) {
            $attach[$id] = ['position' => $next++];
        }

        if ($attach !== []) {
            $this->mediaCollection($collection)->attach($attach);
        }
    }

    public function detachAllMedia(): void
    {
        $ids = $this->media()->pluck('media.id')->all();

        $this->media()->detach();

        Media::touchAfterUnlinking($ids);
    }
}
