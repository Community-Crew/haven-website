<?php

namespace App\Filament\Support;

use App\Models\Media;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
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

                $record->setPhoto($media);

                activity()
                    ->performedOn($record)
                    ->causedBy(auth()->user())
                    ->event('updated')
                    ->log($media ? 'Photo changed' : __('Photo removed'));

                Notification::make()->title($media ? __('Photo saved') : __('Photo removed'))->success()->send();
            });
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
