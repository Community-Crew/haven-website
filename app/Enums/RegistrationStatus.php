<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RegistrationStatus: string implements HasColor, HasLabel
{
    case REGISTERED = 'registered';
    case WAITLISTED = 'waitlisted';
    case CANCELLED = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::REGISTERED => 'Registered',
            self::WAITLISTED => 'Waiting list',
            self::CANCELLED => 'Cancelled',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::REGISTERED => 'success',
            self::WAITLISTED => 'warning',
            self::CANCELLED => 'gray',
        };
    }
}
