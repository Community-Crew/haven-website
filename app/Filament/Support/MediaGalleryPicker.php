<?php

namespace App\Filament\Support;

use App\Models\Media;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Same idea as MediaCoverPicker, but for a collection that can hold more
 * than one image (e.g. a room's several check-in example photos) instead of
 * a single cover. Unlike MediaCoverPicker this doesn't offer a "choose from
 * existing library" toggle - reusing library files across a multi-image
 * gallery hasn't come up as a need.
 *
 * The order of the field is kept (as the link's position, see HasMedia).
 *
 * The field's state is a plain array of Media paths (Filament's FileUpload
 * already treats an array of disk paths as "already uploaded" for preview
 * and reordering, the same way a single path does for MediaCoverPicker).
 * Call hydrate() from mutateFormDataBeforeFill() and sync() from an
 * afterCreate/afterSave hook, exactly like MediaCoverPicker.
 */
class MediaGalleryPicker
{
    /**
     * @return array<int, Component>
     */
    public static function formComponents(
        string $statePath,
        string $collection,
        string $label = 'Photos',
        bool $required = false,
    ): array {
        return [
            FileUpload::make($statePath)
                ->label($label)
                ->disk('hetzner')
                ->directory("media/{$collection}")
                ->visibility('private')
                ->image()
                ->multiple()
                ->reorderable()
                ->appendFiles()
                ->saveUploadedFileUsing(
                    fn (TemporaryUploadedFile $file) => Media::createFromUploadedFile($file, $collection)->path
                )
                ->required($required),
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function hydrate(?Model $record, string $statePath, string $collection): array
    {
        if (! $record) {
            return [$statePath => []];
        }

        return [
            $statePath => $record->mediaCollection($collection)->pluck('path')->all(),
        ];
    }

    /**
     * Call after the record is saved with the raw submitted form data.
     * Makes the field's files - in the field's order - exactly this record's
     * photos for the collection. Removing a photo only unlinks it here; any
     * other record using the same file keeps it.
     */
    public static function sync(Model $record, string $statePath, string $collection, array $data): void
    {
        $paths = array_values($data[$statePath] ?? []);

        // $paths is client-submitted Livewire state, so it can name any file
        // on disk - reusable() keeps residents' private uploads out.
        $ids = $paths === []
            ? collect()
            : Media::query()->reusable()->whereIn('path', $paths)->pluck('id', 'path');

        $record->syncMediaCollection(
            $collection,
            collect($paths)->map(fn (string $path) => $ids[$path] ?? null)->filter(),
        );
    }
}
