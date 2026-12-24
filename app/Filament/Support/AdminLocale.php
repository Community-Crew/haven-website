<?php

namespace App\Filament\Support;

use App\Models\User;

/**
 * The admin panel's language per admin: English or Dutch, switched from the
 * user menu. Parts not translated yet stay English either way.
 */
class AdminLocale
{
    public const DEFAULT = 'en';

    public static function for(?User $user): string
    {
        $locale = $user?->admin_locale;

        return in_array($locale, User::LOCALES, true) ? $locale : self::DEFAULT;
    }

    public static function toggle(User $user): void
    {
        $user->forceFill(['admin_locale' => self::for($user) === 'nl' ? 'en' : 'nl'])->save();
    }
}
