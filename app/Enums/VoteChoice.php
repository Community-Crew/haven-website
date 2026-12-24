<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum VoteChoice: string implements HasLabel
{
    case FOR = 'for';
    case AGAINST = 'against';
    case BLANK = 'blank';

    public function getLabel(): string
    {
        return match ($this) {
            self::FOR => __('For'),
            self::AGAINST => __('Against'),
            self::BLANK => __('Blank'),
        };
    }
}
