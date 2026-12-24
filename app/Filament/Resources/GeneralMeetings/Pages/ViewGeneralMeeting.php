<?php

namespace App\Filament\Resources\GeneralMeetings\Pages;

use App\Filament\Pages\CheckMemberCard;
use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Models\GeneralMeeting;
use App\Services\GeneralMeetingService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewGeneralMeeting extends ViewRecord
{
    protected static string $resource = GeneralMeetingResource::class;

    /**
     * The overview, attendance, proxies and votes in advance as tabs side
     * by side at the top, instead of the lists far down below the figures.
     */
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'Overview';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scan')
                ->label('Scan passes')
                ->icon(Heroicon::QrCode)
                ->url(fn (GeneralMeeting $record) => CheckMemberCard::getUrl(['meeting' => $record->id]))
                ->visible(fn (GeneralMeeting $record) => auth()->user()->can('update', $record)),
            Action::make('minutes')
                ->label('Download minutes')
                ->icon(Heroicon::ArrowDownTray)
                ->color('gray')
                ->visible(fn (GeneralMeeting $record) => $record->minutes_path !== null)
                ->url(fn (GeneralMeeting $record) => $record->minutesUrl(), shouldOpenInNewTab: true),
            Action::make('close')
                ->label('End meeting')
                ->icon(Heroicon::Stop)
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription('Everyone still checked in is marked as having left now.')
                ->visible(fn (GeneralMeeting $record) => $record->attendances()->whereNull('left_at')->exists())
                ->authorize(fn (GeneralMeeting $record) => auth()->user()->can('update', $record))
                ->action(function (GeneralMeeting $record) {
                    $count = app(GeneralMeetingService::class)->close($record);

                    Notification::make()->title("{$count} checked out")->success()->send();
                }),
            EditAction::make(),
        ];
    }
}
