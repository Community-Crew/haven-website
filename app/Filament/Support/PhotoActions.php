<?php

namespace App\Filament\Support;

use App\Models\Media;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The board's member photo: shown at the door when a pass is scanned, so
 * they can see the pass is really this person's. Only whoever holds
 * User::PHOTO_PERMISSION sees or changes it.
 */
class PhotoActions
{
    /**
     * Photos are only ever looked at small, on a phone at the door.
     */
    public const MAX_DIMENSION = 800;

    /**
     * A 600x800 JPEG from the camera is far under this.
     */
    public const MAX_SNAPSHOT_BYTES = 5 * 1024 * 1024;

    public static function manage(): Action
    {
        return Action::make('memberPhoto')
            ->label(__('Photo'))
            ->icon('heroicon-m-camera')
            ->color('gray')
            ->visible(fn (?User $record): bool => $record !== null && (bool) auth()->user()?->can(User::PHOTO_PERMISSION))
            ->modalHeading(fn (User $record): string => __('Photo of :name', ['name' => $record->name]))
            ->modalDescription(__('Only the board sees this photo: here and when scanning their Haven pass.'))
            ->modalSubmitActionLabel(__('Save'))
            ->fillForm(fn (User $record): array => ['photo' => $record->photo()?->path])
            ->schema([
                FileUpload::make('photo')
                    ->hiddenLabel()
                    ->disk('hetzner')
                    ->directory('media/'.User::PHOTO_COLLECTION)
                    ->visibility('private')
                    ->image()
                    ->imageEditor()
                    ->imageAspectRatio('3:4')
                    ->automaticallyCropImagesToAspectRatio()
                    ->maxSize(15 * 1024)
                    ->saveUploadedFileUsing(fn (TemporaryUploadedFile $file): string => Media::createFromUploadedFile(
                        $file,
                        User::PHOTO_COLLECTION,
                        maxDimension: self::MAX_DIMENSION,
                    )->path),
            ])
            ->action(function (User $record, array $data): void {
                $path = $data['photo'] ?? null;
                $current = $record->photo();

                if ($current?->path === $path) {
                    return;
                }

                $media = $path === null ? null : self::uploadedPhoto($record, $path);

                if ($path !== null && $media === null) {
                    Notification::make()->title(__('That photo could not be found. Upload it again.'))->danger()->send();

                    return;
                }

                self::store($record, $media);
            });
    }

    /**
     * Takes the photo with the device's camera, right in the admin - for a
     * member standing at the desk. Works on phones and laptops alike.
     */
    public static function takeWithCamera(): Action
    {
        return Action::make('memberPhotoCamera')
            ->label(__('Take photo'))
            ->icon('heroicon-m-video-camera')
            ->color('gray')
            ->visible(fn (?User $record): bool => $record !== null && (bool) auth()->user()?->can(User::PHOTO_PERMISSION))
            ->modalHeading(fn (User $record): string => __('Photo of :name', ['name' => $record->name]))
            ->modalDescription(__('Only the board sees this photo: here and when scanning their Haven pass.'))
            ->modalSubmitActionLabel(__('Save'))
            ->modalWidth('md')
            ->schema([
                ViewField::make('snapshot')
                    ->hiddenLabel()
                    ->view('filament.forms.camera-photo')
                    ->required()
                    ->validationMessages(['required' => __('Take the photo first.')]),
            ])
            ->action(function (User $record, array $data): void {
                $file = self::fromDataUrl((string) ($data['snapshot'] ?? ''));

                if (! $file) {
                    Notification::make()->title(__('That photo could not be read. Take it again.'))->danger()->send();

                    throw new Halt;
                }

                try {
                    self::store($record, Media::createFromUploadedFile($file, User::PHOTO_COLLECTION, maxDimension: self::MAX_DIMENSION));
                } finally {
                    @unlink($file->getPathname());
                }
            });
    }

    /**
     * A JPEG or PNG the camera field sent as a data URL, as an upload -
     * or null if it's anything else, or too big.
     */
    public static function fromDataUrl(string $dataUrl): ?UploadedFile
    {
        if (! preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $match) || strlen($match[2]) > self::MAX_SNAPSHOT_BYTES * 4 / 3) {
            return null;
        }

        $bytes = base64_decode($match[2], true);

        if ($bytes === false || @getimagesizefromstring($bytes) === false) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'member-photo-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, "camera.{$match[1]}", "image/{$match[1]}", test: true);
    }

    private static function store(User $record, ?Media $media): void
    {
        $record->setPhoto($media);

        activity()
            ->performedOn($record)
            ->causedBy(auth()->user())
            ->event('updated')
            ->log($media ? 'Photo changed' : 'Photo removed');

        Notification::make()->title($media ? __('Photo saved') : __('Photo removed'))->success()->send();
    }

    /**
     * The path is client-submitted Livewire state: only take a member photo
     * that was just uploaded (nothing links to it yet) or is already theirs.
     */
    private static function uploadedPhoto(User $record, string $path): ?Media
    {
        return Media::query()
            ->where('collection', User::PHOTO_COLLECTION)
            ->where('path', $path)
            ->where(fn ($query) => $query
                ->whereDoesntHave('links')
                ->orWhereHas('links', fn ($links) => $links
                    ->where('mediable_type', $record->getMorphClass())
                    ->where('mediable_id', $record->getKey())))
            ->first();
    }
}
