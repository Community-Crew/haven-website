<?php

namespace App\Enums;

enum SubletEndReason: string
{
    case EXPIRED = 'expired';
    case ENDED_BY_RESIDENT = 'ended_by_resident';
    case ENDED_BY_BOARD = 'ended_by_board';
    case RESIDENT_MOVED_OUT = 'resident_moved_out';
    case SUBLETTER_LEFT = 'subletter_left';

    public function getLabel(): string
    {
        return match ($this) {
            self::EXPIRED => 'End date passed',
            self::ENDED_BY_RESIDENT => 'Ended by the resident',
            self::ENDED_BY_BOARD => 'Ended by the board',
            self::RESIDENT_MOVED_OUT => 'Resident moved out',
            self::SUBLETTER_LEFT => 'Subletter left',
        };
    }
}
