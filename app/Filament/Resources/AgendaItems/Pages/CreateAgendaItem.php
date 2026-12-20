<?php

namespace App\Filament\Resources\AgendaItems\Pages;

use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Resources\AgendaItems\Schemas\AgendaItemForm;
use App\Filament\Support\MediaCoverPicker;
use App\Models\Agenda;
use App\Services\ActivitySeriesService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Carbon;

class CreateAgendaItem extends CreateRecord
{
    protected static string $resource = AgendaItemResource::class;

    protected ?array $pendingCoverImageData = null;

    /** @var list<Carbon> */
    protected array $repeatStarts = [];

    /**
     * The calendar links here with ?start=… when a time slot is clicked,
     * an agenda's page with ?agenda=….
     */
    protected function fillForm(): void
    {
        parent::fillForm();

        if ($start = AgendaItemResource::startFromRequest(request()->query('start'))) {
            $this->data['start_date'] = $start->format('Y-m-d H:i:s');
            $this->data['end_date'] = $start->copy()->addHours(2)->format('Y-m-d H:i:s');
        }

        // From an agenda's own page.
        if (($agenda = request()->query('agenda')) && Agenda::query()->whereKey($agenda)->exists()) {
            $this->data['agenda_id'] = (int) $agenda;
        }
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->repeatStarts = AgendaItemForm::pullSeriesOptions($data)['starts'];
        $this->pendingCoverImageData = $data;

        return $data;
    }

    protected function afterCreate(): void
    {
        MediaCoverPicker::sync(
            $this->record,
            AgendaItemForm::COVER_STATE_KEY,
            AgendaItemForm::COVER_COLLECTION,
            $this->pendingCoverImageData ?? [],
        );

        $created = app(ActivitySeriesService::class)->repeat($this->record, $this->repeatStarts);

        if ($created->isNotEmpty()) {
            Notification::make()
                ->title('Series created')
                ->body(($created->count() + 1).' dates, the last on '.$created->last()->startsAt()->translatedFormat('l j F Y').'.')
                ->success()
                ->send();
        }
    }

    protected function getRedirectUrl(): string
    {
        return AgendaItemResource::getUrl('index', ['date' => $this->record->startsAt()->toDateString()]);
    }
}
