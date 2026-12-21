<?php

namespace App\Filament\Resources\AgendaExports\Pages;

use App\Filament\Resources\AgendaExports\AgendaExportResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAgendaExports extends ListRecords
{
    protected static string $resource = AgendaExportResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
