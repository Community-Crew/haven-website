<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Who may sign up for an activity, chosen per activity.
 */
enum RegistrationAudience: string implements HasLabel
{
    /** Living at Haven right now, member or not. */
    case RESIDENTS = 'residents';

    /** Active members of the association, wherever they live. */
    case MEMBERS = 'members';

    /** Anyone with a Haven account. */
    case EVERYONE = 'everyone';

    public function getLabel(): string
    {
        return match ($this) {
            self::RESIDENTS => 'Residents',
            self::MEMBERS => 'Members only',
            self::EVERYONE => 'Everyone with an account',
        };
    }
}
