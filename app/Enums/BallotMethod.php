<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a ballot is held (statutes art. 17.7). Voting digitally in the room
 * isn't one of them: the statutes don't provide for it (yet).
 */
enum BallotMethod: string implements HasLabel
{
    case ORAL = 'oral';
    case PAPER = 'paper';
    case ROLL_CALL = 'roll_call';
    case ACCLAMATION = 'acclamation';

    public function getLabel(): string
    {
        return match ($this) {
            self::ORAL => 'Oral / show of hands',
            self::PAPER => 'Closed ballot papers',
            self::ROLL_CALL => 'Roll call (per member)',
            self::ACCLAMATION => 'Acclamation',
        };
    }
}
