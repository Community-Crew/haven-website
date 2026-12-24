<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a ballot is held: orally or with ballot papers (statutes art. 17.7),
 * or in the app when the board opened voting by electronic means with the
 * invitation (art. 15.5).
 */
enum BallotMethod: string implements HasLabel
{
    case ORAL = 'oral';
    case PAPER = 'paper';
    case ROLL_CALL = 'roll_call';
    case ACCLAMATION = 'acclamation';
    // Through the app, when the board opened that for the meeting (art. 15.5).
    case ELECTRONIC = 'electronic';

    /**
     * Ballots that know who could vote by name, frozen when they open.
     */
    public function hasSlots(): bool
    {
        return in_array($this, [self::ROLL_CALL, self::ELECTRONIC], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::ORAL => __('Oral / show of hands'),
            self::PAPER => __('Closed ballot papers'),
            self::ROLL_CALL => __('Roll call (per member)'),
            self::ACCLAMATION => __('Acclamation'),
            self::ELECTRONIC => __('In the app (art. 15.5)'),
        };
    }
}
