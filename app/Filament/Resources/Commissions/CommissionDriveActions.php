<?php

namespace App\Filament\Resources\Commissions;

use App\Models\Organisation;
use App\Services\CommissionDriveSync;
use App\Services\GoogleWorkspaceService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The commission page's shared drive actions: make a drive, open it, and
 * bring access in line right now instead of waiting for the queue.
 */
final class CommissionDriveActions
{
    public static function group(): ActionGroup
    {
        return ActionGroup::make([self::open(), self::create(), self::sync()])
            ->label('Shared drive')
            ->icon('heroicon-m-folder')
            ->button()
            // A group isn't handed the record, so each action checks it.
            ->visible(fn (): bool => CommissionDriveSync::enabled());
    }

    private static function open(): Action
    {
        return Action::make('openDrive')
            ->label('Open drive')
            ->icon('heroicon-m-arrow-top-right-on-square')
            ->url(fn (Organisation $record): string => 'https://drive.google.com/drive/folders/'.$record->google_drive_id, shouldOpenInNewTab: true)
            ->visible(fn (Organisation $record): bool => $record->is_commission && filled($record->google_drive_id));
    }

    private static function create(): Action
    {
        return Action::make('createDrive')
            ->label('Create shared drive')
            ->icon('heroicon-m-plus')
            ->visible(fn (Organisation $record): bool => $record->is_commission && blank($record->google_drive_id) && self::canEdit($record))
            ->requiresConfirmation()
            ->modalDescription(fn (Organisation $record): string => "Makes a shared drive called \"{$record->name}\" and gives everyone holding a position with a drive role access through a Google group per position.")
            ->action(function (Organisation $record): void {
                try {
                    $record->update(['google_drive_id' => app(GoogleWorkspaceService::class)->createSharedDrive($record->name)]);
                } catch (Throwable $e) {
                    Log::warning('Creating a commission drive failed', ['commission' => $record->slug, 'error' => $e->getMessage()]);
                    Notification::make()->title('Could not create the drive')->body($e->getMessage())->danger()->send();

                    return;
                }

                self::runSync($record, 'Shared drive created');
            });
    }

    private static function sync(): Action
    {
        return Action::make('syncDrive')
            ->label('Sync access now')
            ->icon('heroicon-m-arrow-path')
            ->visible(fn (Organisation $record): bool => $record->is_commission && filled($record->google_drive_id) && self::canEdit($record))
            ->action(fn (Organisation $record) => self::runSync($record, 'Drive access is up to date'));
    }

    private static function runSync(Organisation $record, string $title): void
    {
        try {
            $changes = app(CommissionDriveSync::class)->syncCommission($record);
        } catch (Throwable $e) {
            Log::warning('Commission drive sync failed', ['commission' => $record->slug, 'error' => $e->getMessage()]);
            Notification::make()->title('Syncing drive access failed')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title($title)
            ->body($changes === [] ? 'Nothing needed changing.' : implode("\n", $changes))
            ->success()
            ->send();
    }

    private static function canEdit(Organisation $record): bool
    {
        return (bool) Auth::user()?->can('update', $record);
    }
}
