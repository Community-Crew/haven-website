<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a general meeting agenda item is, and so how it's voted on
 * (statutes art. 17, 19 and 20).
 */
enum AgendaItemType: string implements HasLabel
{
    case INFO = 'info';
    case PROPOSAL = 'proposal';
    case STATUTE_AMENDMENT = 'statute_amendment';
    case DISSOLUTION = 'dissolution';
    case ELECTION = 'election';

    public function getLabel(): string
    {
        return match ($this) {
            self::INFO => 'No vote (information, discussion)',
            self::PROPOSAL => 'Proposal (majority)',
            self::STATUTE_AMENDMENT => 'Statute amendment (2/3, art. 19)',
            self::DISSOLUTION => 'Dissolution (2/3, art. 20)',
            self::ELECTION => 'Election of a person (art. 17.5)',
        };
    }

    public function isVoted(): bool
    {
        return $this !== self::INFO;
    }

    /**
     * Two thirds of the votes cast, with two thirds of the members present
     * or represented (art. 19.3, and 20.1 for dissolution).
     */
    public function needsQualifiedMajority(): bool
    {
        return in_array($this, [self::STATUTE_AMENDMENT, self::DISSOLUTION], true);
    }
}
