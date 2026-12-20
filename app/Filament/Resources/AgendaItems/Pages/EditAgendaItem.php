<?php

namespace App\Filament\Resources\AgendaItems\Pages;

use App\Filament\Resources\AgendaItems\AgendaItemPageActions;
use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Resources\AgendaItems\Schemas\AgendaItemForm;
use App\Filament\Support\MediaCoverPicker;
use App\Services\ActivitySeriesService;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditAgendaItem extends EditRecord
{
    protected static string $resource = AgendaItemResource::class;

    protected ?array $pendingCoverImageData = null;

    protected bool $applyToFollowing = false;

    /** @var array{start_date: string, end_date: string}|null */
    protected ?array $timesBefore = null;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            AgendaItemPageActions::duplicate(),
            DeleteAction::make(),
            AgendaItemPageActions::deleteFollowing(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [
            ...$data,
            ...MediaCoverPicker::hydrate($this->record, AgendaItemForm::COVER_STATE_KEY, AgendaItemForm::COVER_COLLECTION),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->applyToFollowing = AgendaItemForm::pullSeriesOptions($data)['following'];
        $this->timesBefore = [
            'start_date' => (string) $this->record->getOriginal('start_date'),
            'end_date' => (string) $this->record->getOriginal('end_date'),
        ];
        $this->pendingCoverImageData = $data;

        return $data;
    }

    protected function afterSave(): void
    {
        MediaCoverPicker::sync(
            $this->record,
            AgendaItemForm::COVER_STATE_KEY,
            AgendaItemForm::COVER_COLLECTION,
            $this->pendingCoverImageData ?? [],
        );

        if ($this->applyToFollowing && $this->timesBefore) {
            $count = app(ActivitySeriesService::class)->applyToFollowing($this->record->refresh(), $this->timesBefore);

            Notification::make()
                ->title($count === 1 ? '1 later date changed too' : "{$count} later dates changed too")
                ->success()
                ->send();
        }
    }
}
