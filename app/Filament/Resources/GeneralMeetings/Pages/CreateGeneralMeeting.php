<?php

namespace App\Filament\Resources\GeneralMeetings\Pages;

use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use Filament\Resources\Pages\CreateRecord;

class CreateGeneralMeeting extends CreateRecord
{
    protected static string $resource = GeneralMeetingResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
