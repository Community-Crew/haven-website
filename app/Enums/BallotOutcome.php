<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum BallotOutcome: string implements HasLabel
{
    case ADOPTED = 'adopted';
    case REJECTED = 'rejected';
    // Art. 19.3: not enough members present or represented.
    case NO_QUORUM = 'no_quorum';
    case ELECTED = 'elected';
    // Art. 17.5: no absolute majority, another round.
    case NEXT_ROUND = 'next_round';
    // Art. 17.5: a tie that only lot can settle.
    case LOT_NEEDED = 'lot_needed';

    public function getLabel(): string
    {
        return match ($this) {
            self::ADOPTED => 'Adopted',
            self::REJECTED => 'Rejected',
            self::NO_QUORUM => 'Not decided: under 2/3 present',
            self::ELECTED => 'Elected',
            self::NEXT_ROUND => 'No majority: next round',
            self::LOT_NEEDED => 'Tie: draw lots',
        };
    }
}
