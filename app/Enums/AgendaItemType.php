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
            self::INFO => __('No vote (information, discussion)'),
            self::PROPOSAL => __('Proposal (majority)'),
            self::STATUTE_AMENDMENT => __('Statute amendment (2/3, art. 19)'),
            self::DISSOLUTION => __('Dissolution (2/3, art. 20)'),
            self::ELECTION => __('Election of a person (art. 17.5)'),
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
