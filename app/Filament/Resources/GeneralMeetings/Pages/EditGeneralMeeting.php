<?php

namespace App\Filament\Resources\GeneralMeetings\Pages;

use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditGeneralMeeting extends EditRecord
{
    protected static string $resource = GeneralMeetingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->modalDescription(__('This also removes who attended, the proxies and the minutes.')),
        ];
    }
}
