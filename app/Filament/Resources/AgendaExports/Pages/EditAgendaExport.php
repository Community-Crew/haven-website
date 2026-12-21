<?php

namespace App\Filament\Resources\AgendaExports\Pages;

use App\Filament\Resources\AgendaExports\AgendaExportResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAgendaExport extends EditRecord
{
    protected static string $resource = AgendaExportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AgendaExportResource::makeNowAction(),
            DeleteAction::make(),
        ];
    }
}
