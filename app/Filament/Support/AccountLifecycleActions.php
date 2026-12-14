<?php

namespace App\Filament\Support;

use App\Models\RegistrationCode;
use App\Models\User;
use App\Services\ResidentOffboardingService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Throwable;

/**
 * Turning an account on and off, in the order it usually goes: activate,
 * mark as moved out (undoable until the retention period ends), anonymize.
 * Each action only shows when it's the next possible step for the user, so
 * the same set works in the users table's row menu and on a user's page.
 */
class AccountLifecycleActions
{
    /**
     * @return array<int, Action>
     */
    public static function all(): array
    {
        return [
            self::activate(),
            self::markMovedOut(),
            self::undoMoveOut(),
            self::deactivate(),
            self::anonymizeNow(),
        ];
    }

    public static function activate(string $name = 'activate'): Action
    {
        return Action::make($name)
            ->label('Activate Now')
            ->icon('heroicon-m-check-circle')
            ->color('success')
            ->visible(fn ($record) => $record?->activated_at === null && ! $record?->isFormerResident())
            ->action(function ($record) {
                $record->update(['activated_at' => now()]);

                // A subletter came in on a sublet code, not the unit's own.
                if ($record->unit_id && ! $record->isSubletter()) {
                    RegistrationCode::where('unit_id', $record->unit_id)
                        ->update(['is_used' => true]);
                }

                Notification::make()
                    ->title('User account activated')
                    ->success()
                    ->send();
            });
    }

    public static function markMovedOut(): Action
    {
        return Action::make('markMovedOut')
            ->label('Mark as moved out')
            ->icon('heroicon-m-arrow-right-start-on-rectangle')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(self::movedOutDescription())
            ->authorize('update')
            ->visible(fn (User $record) => ! $record->isFormerResident())
            ->action(function (User $record, ResidentOffboardingService $offboarding) {
                if ($offboarding->markMovedOut($record)) {
                    $offboarding->sendMovedOutNotice($record);
                }

                Notification::make()
                    ->title('Marked as moved out')
                    ->body('They have been emailed. Their data will be anonymized on '.$record->anonymizesAt()->format('d/m/Y').'.')
                    ->success()
                    ->send();
            });
    }

    public static function undoMoveOut(): Action
    {
        return Action::make('undoMoveOut')
            ->label('Undo move-out')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(fn (User $record): string => ($record->previousUnit
                ? "Cancels the scheduled anonymization and puts them back in {$record->previousUnit->name}. "
                : 'Cancels the scheduled anonymization. ')
                .'It does not re-activate them - use "Activate Now" afterwards, or give them a registration code.')
            ->authorize('update')
            ->visible(fn (User $record) => $record->moved_out_at !== null && $record->anonymized_at === null)
            ->action(function (User $record, ResidentOffboardingService $offboarding) {
                $offboarding->undoMoveOut($record);

                Notification::make()->title('Move-out undone')->success()->send();
            });
    }

    public static function anonymizeNow(): Action
    {
        return Action::make('anonymizeNow')
            ->label('Anonymize now')
            ->icon('heroicon-m-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Anonymize this user now?')
            ->modalDescription('For erasure requests. Deletes their Keycloak account and permanently wipes their name, email, check-in/out photos, notes, sent-mail and audit history. Reservations stay as anonymous statistics. This cannot be undone.')
            ->modalSubmitActionLabel('Anonymize permanently')
            ->authorize('delete')
            ->visible(fn (User $record) => $record->anonymized_at === null)
            ->action(function (User $record, ResidentOffboardingService $offboarding) {
                try {
                    $offboarding->anonymize($record);
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Could not anonymize')
                        ->body('Deleting the Keycloak account failed, so nothing was changed. Try again later.')
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()->title('User anonymized')->success()->send();
            });
    }

    public static function deactivate(string $name = 'deactivate'): Action
    {
        return Action::make($name)
            ->label('Deactivate')
            ->icon('heroicon-m-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn ($record) => $record?->activated_at !== null)
            ->action(function ($record) {
                $record->update(['activated_at' => null]);

                // A subletter came in on a sublet code, not the unit's own.
                if ($record->unit_id && ! $record->isSubletter()) {
                    RegistrationCode::where('unit_id', $record->unit_id)
                        ->update(['is_used' => false]);
                }

                Notification::make()
                    ->title('User account deactivated')
                    ->warning()
                    ->send();
            });
    }

    public static function movedOutDescription(): string
    {
        return sprintf(
            'They lose access, open memberships and board positions end, and they get an email saying their account and personal data will be anonymized in %d days. Until then this can be undone.',
            ResidentOffboardingService::RETENTION_DAYS,
        );
    }
}
