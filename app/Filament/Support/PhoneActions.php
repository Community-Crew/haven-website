<?php

namespace App\Filament\Support;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\PhoneVerificationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * An admin's say over a resident's phone number, next to the WhatsApp
 * verification they do themselves: vouch for it (checked in person), make
 * them verify again, or take a wrong or misused number off the account.
 * The number itself never goes into the log, only what was done.
 */
class PhoneActions
{
    /**
     * @return array<int, Action>
     */
    public static function all(): array
    {
        return [
            self::markVerified(),
            self::resetVerification(),
            self::remove(),
        ];
    }

    public static function markVerified(): Action
    {
        return Action::make('markPhoneVerified')
            ->label('Mark number as verified')
            ->icon('heroicon-m-check-badge')
            ->color('success')
            ->visible(fn (?User $record): bool => self::canManage($record)
                && filled($record->phone)
                && $record->phone_verified_at === null)
            ->requiresConfirmation()
            ->modalHeading('Mark this number as verified?')
            ->modalDescription('Only when you know it\'s theirs - for example, you called it or checked it in person. It counts the same as verifying over WhatsApp.')
            ->modalSubmitActionLabel('Mark as verified')
            ->action(function (User $record): void {
                $record->forceFill(['phone_verified_at' => now()])->save();

                self::log($record, 'Phone number verified by an admin');

                Notification::make()->title('Number marked as verified')->success()->send();
            });
    }

    public static function resetVerification(): Action
    {
        return Action::make('resetPhoneVerification')
            ->label('Reset verification')
            ->icon('heroicon-m-arrow-path')
            ->color('warning')
            ->visible(fn (?User $record): bool => self::canManage($record)
                && $record->phone_verified_at !== null)
            ->requiresConfirmation()
            ->modalHeading('Reset the verification?')
            ->modalDescription('They keep the number, but have to verify it over WhatsApp again. While verification is required, they can\'t reserve until they do.')
            ->modalSubmitActionLabel('Reset')
            ->action(function (User $record): void {
                $record->forceFill(['phone_verified_at' => null])->save();

                self::log($record, 'Phone verification reset by an admin');

                Notification::make()->title('Verification reset')->success()->send();
            });
    }

    public static function remove(): Action
    {
        return Action::make('removePhone')
            ->label('Remove number')
            ->icon('heroicon-m-trash')
            ->color('danger')
            ->visible(fn (?User $record): bool => self::canManage($record) && filled($record->phone))
            ->requiresConfirmation()
            ->modalHeading('Remove this phone number?')
            ->modalDescription('The number is deleted from the account. They have to enter (and verify) a new one before they can reserve again.')
            ->modalSubmitActionLabel('Remove')
            ->action(function (User $record): void {
                // Clearing the number also clears its verification and hash
                // (User::booted()).
                $record->forceFill(['phone' => null])->save();

                self::log($record, 'Phone number removed by an admin');

                Notification::make()->title('Number removed')->success()->send();
            });
    }

    /**
     * The panel-wide switch: whether reserving needs a number verified over
     * WhatsApp at all.
     */
    public static function toggleRequired(): Action
    {
        return Action::make('togglePhoneVerification')
            ->label(fn () => AppSetting::phoneVerificationRequired() ? 'Verification: required' : 'Verification: optional')
            ->icon(Heroicon::ShieldCheck)
            ->color('gray')
            ->visible(fn () => (bool) Auth::user()?->can('Update:Membership'))
            ->requiresConfirmation()
            ->modalHeading(fn () => AppSetting::phoneVerificationRequired() ? 'Make phone verification optional?' : 'Require phone verification?')
            ->modalDescription(fn () => AppSetting::phoneVerificationRequired()
                ? 'Residents can reserve again with any real-looking phone number.'
                : (app(PhoneVerificationService::class)->enabled()
                    ? 'Residents can only reserve after verifying their phone number over WhatsApp. The app asks them to when they try to reserve.'
                    : 'WhatsApp isn\'t set up on the server (WHATSAPP_NUMBER / WHATSAPP_APP_SECRET), so nobody could verify - turn this on once it is.'))
            ->modalSubmitAction(fn ($action) => $action->disabled(! AppSetting::phoneVerificationRequired() && ! app(PhoneVerificationService::class)->enabled()))
            ->modalSubmitActionLabel(fn () => AppSetting::phoneVerificationRequired() ? 'Make optional' : 'Require')
            ->action(function () {
                $required = ! AppSetting::phoneVerificationRequired();
                AppSetting::set(AppSetting::PHONE_VERIFICATION_REQUIRED, $required);

                Notification::make()->title($required ? 'Phone verification required' : 'Phone verification optional')->success()->send();
            });
    }

    private static function canManage(?User $record): bool
    {
        return $record !== null && (bool) auth()->user()?->can('update', $record);
    }

    private static function log(User $user, string $description): void
    {
        activity()
            ->performedOn($user)
            ->causedBy(auth()->user())
            ->event('updated')
            ->log($description);
    }
}
