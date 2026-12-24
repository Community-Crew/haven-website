<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * In what capacity someone is at a general meeting - statutes art. 15.1
 * (who has access), 15.2 (others the board lets in) and 6.8 (a suspended
 * member defending their appeal). Only MEMBER can vote.
 */
enum AttendanceCapacity: string implements HasLabel
{
    case MEMBER = 'member';
    case APPEAL = 'appeal';
    case BOARD = 'board';
    case ADVISORY_COUNCIL = 'advisory_council';
    case FINANCIAL_COMMITTEE = 'financial_committee';
    case GUEST = 'guest';

    public function getLabel(): string
    {
        return match ($this) {
            self::MEMBER => __('Member'),
            self::APPEAL => __('Suspended, for their appeal'),
            self::BOARD => __('Board member (not a member)'),
            self::ADVISORY_COUNCIL => __('Advisory council'),
            self::FINANCIAL_COMMITTEE => __('Financial committee'),
            self::GUEST => __('Guest admitted by the board'),
        };
    }

    /**
     * What the board adds by hand for someone who isn't a member.
     *
     * @return array<string, string>
     */
    public static function nonMemberOptions(): array
    {
        return collect([self::BOARD, self::ADVISORY_COUNCIL, self::FINANCIAL_COMMITTEE, self::GUEST])
            ->mapWithKeys(fn (self $capacity) => [$capacity->value => $capacity->getLabel()])
            ->all();
    }
}
