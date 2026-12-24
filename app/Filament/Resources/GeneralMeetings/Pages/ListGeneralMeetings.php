<?php

namespace App\Filament\Resources\GeneralMeetings\Pages;

use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListGeneralMeetings extends ListRecords
{
    protected static string $resource = GeneralMeetingResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
