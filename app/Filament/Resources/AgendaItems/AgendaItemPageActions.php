<?php

namespace App\Filament\Resources\AgendaItems;

use App\Models\AgendaItem;
use App\Services\ActivitySeriesService;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Actions on one activity, shared by its view and edit pages.
 */
class AgendaItemPageActions
{
    /**
     * A copy on another date - for something that comes back, but not on a
     * fixed rhythm. Duplicating is creating, so it takes the create right.
     */
    public static function duplicate(): Action
    {
        return Action::make('duplicate')
            ->label('Duplicate')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->visible(fn (AgendaItem $record): bool => (bool) Auth::user()?->can('create', AgendaItem::class) && (bool) Auth::user()?->can('view', $record))
            ->modalHeading('Duplicate to another date')
            ->modalDescription('Copies everything except the sign-ups. You can change the copy afterwards.')
            ->modalSubmitActionLabel('Duplicate')
            ->schema([
                DateTimePicker::make('start')
                    ->label('Starts')
                    ->seconds(false)
                    ->minutesStep(5)
                    ->default(fn (AgendaItem $record): string => $record->startsAt()->addWeek()->format('Y-m-d H:i:s'))
                    ->required(),
            ])
            ->action(function (AgendaItem $record, array $data, Action $action): void {
                $copy = app(ActivitySeriesService::class)->duplicate($record, Carbon::parse($data['start']));

                Notification::make()->title('Duplicated')->success()->send();

                $action->redirect(AgendaItemResource::getUrl('edit', ['record' => $copy]));
            });
    }

    public static function deleteFollowing(): Action
    {
        return Action::make('deleteFollowing')
            ->label('Delete this and following')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (AgendaItem $record): bool => filled($record->series_id)
                && ! $record->trashed()
                && (bool) Auth::user()?->can('delete', $record))
            ->requiresConfirmation()
            ->modalHeading('Delete this and all following dates?')
            ->modalDescription(fn (AgendaItem $record): string => 'Deletes this date and the '.$record->followingInSeries()->count().' after it in the series. Earlier dates stay.')
            ->action(function (AgendaItem $record, Action $action): void {
                $count = app(ActivitySeriesService::class)->deleteFollowing($record) + 1;
                $record->delete();

                Notification::make()->title("{$count} dates deleted")->success()->send();

                $action->redirect(AgendaItemResource::getUrl('index', ['date' => $record->startsAt()->toDateString()]));
            });
    }
}
