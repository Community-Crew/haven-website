<?php

namespace App\Filament\Resources\AgendaExports\Pages;

use App\Filament\Resources\AgendaExports\AgendaExportResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAgendaExport extends CreateRecord
{
    protected static string $resource = AgendaExportResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
