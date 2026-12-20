<?php

namespace App\Filament\Resources\AgendaItems\Pages;

use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Support\AdminUi;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListAgendaItems extends ListRecords
{
    protected static string $resource = AgendaItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('calendar')
                ->label('Calendar')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->url(AgendaItemResource::getUrl('index'))
                // The workspace tabs link there in the compact layout.
                ->hidden(fn (): bool => AdminUi::isCompact()),
            CreateAction::make(),
        ];
    }
}
