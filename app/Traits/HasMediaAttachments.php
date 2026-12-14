<?php

namespace App\Traits;

use App\Models\Media;

/**
 * Keeps this record's "attachments" media collection (see HasMedia) in sync
 * with whichever files its rich-text column(s) actually embed.
 *
 * MediaRichEditor bakes a stable `/api/v1/media/{uuid}` URL into saved
 * content at upload time, but the parent record doesn't exist yet on a
 * create page - so the link can only be made after the model is actually
 * saved. This trait does that: on every save it re-scans the configured
 * rich-text columns, links any newly-referenced Media and unlinks ones that
 * were removed from the content. Unlinking never deletes the file - the same
 * image may be embedded elsewhere too, and a file nothing uses any more is
 * removed by app:cleanup-unused-media after a grace period.
 */
trait HasMediaAttachments
{
    use HasMedia;

    public const MEDIA_ATTACHMENTS_COLLECTION = 'attachments';

    protected static function bootHasMediaAttachments(): void
    {
        static::saved(function ($model) {
            $model->syncMediaAttachments();
        });
    }

    /**
     * Column names on this model containing rich-text content that may
     * embed Media attachments. Defaults to the model's $mediaAttachmentColumns
     * property; override this method for anything more dynamic.
     */
    public function getMediaAttachmentColumns(): array
    {
        return $this->mediaAttachmentColumns ?? [];
    }

    /**
     * Link every Media file currently referenced in this model's rich-text
     * columns to this record, and unlink any that no longer are.
     */
    public function syncMediaAttachments(): void
    {
        $columns = $this->getMediaAttachmentColumns();

        if (empty($columns)) {
            return;
        }

        $uuids = collect($columns)
            ->flatMap(fn (string $column) => static::extractMediaUuids((string) $this->getAttribute($column)))
            ->unique()
            ->values();

        // Resident check photos are never embeddable, even if someone pastes
        // their UUID into the content.
        $ids = $uuids->isEmpty()
            ? []
            : Media::query()->reusable()->whereIn('uuid', $uuids)->pluck('id')->all();

        $this->syncMediaCollection(self::MEDIA_ATTACHMENTS_COLLECTION, $ids);
    }

    /**
     * @return array<int, string>
     */
    public static function extractMediaUuids(string $content): array
    {
        preg_match_all(
            '#/api/v1/media/([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})#',
            $content,
            $matches,
        );

        return $matches[1] ?? [];
    }
}
