<?php

namespace App\Filament\Resources\GeneralMeetings\Pages;

use App\Filament\Pages\CheckMemberCard;
use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingAgendaItem;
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

    /**
     * What the statutes ask of the invitation, checked against the agenda:
     * seven days' notice with the items listed (art. 18), and a statute
     * change announced as such with its full text out five days before
     * (art. 19.1, 19.2). The invitation itself goes out as before.
     */
    private static function publishWarnings(GeneralMeeting $record): string
    {
        $items = $record->agendaItems()->get();
        $daysLeft = (int) floor(now()->diffInDays($record->starts_at, false));
        $notes = [];

        if ($items->isEmpty()) {
            $notes[] = 'The agenda is still empty.';
        }

        if ($daysLeft < 7) {
            $notes[] = "The meeting is in {$daysLeft} days: the invitation, with the items on it, has to go out at least 7 days before (art. 18).";
        }

        foreach ($items->filter(fn (GeneralMeetingAgendaItem $item) => $item->type->needsQualifiedMajority()) as $item) {
            if (! $item->document_path) {
                $notes[] = "\"{$item->title}\" has no document: the full text has to be open to members at least 5 days before (art. 19.2).";
            } elseif ($daysLeft < 5) {
                $notes[] = "\"{$item->title}\": the full text has to be out at least 5 days before (art. 19.2).";
            }
        }

        return $notes === []
            ? 'Members see the agenda and its documents in the app. Send the invitation as usual.'
            : implode(' ', $notes).' Members see the agenda and its documents in the app; send the invitation as usual.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scan')
                ->label('Scan passes')
                ->icon(Heroicon::QrCode)
                ->url(fn (GeneralMeeting $record) => CheckMemberCard::getUrl(['meeting' => $record->id]))
                ->visible(fn (GeneralMeeting $record) => auth()->user()->can('update', $record)),
            Action::make('publishAgenda')
                ->label('Publish agenda')
                ->icon(Heroicon::Megaphone)
                ->color('gray')
                ->visible(fn (GeneralMeeting $record) => $record->agenda_published_at === null)
                ->authorize(fn (GeneralMeeting $record) => auth()->user()->can('update', $record))
                ->requiresConfirmation()
                ->modalHeading('Publish the agenda in the app?')
                ->modalDescription(fn (GeneralMeeting $record) => self::publishWarnings($record))
                ->action(function (GeneralMeeting $record) {
                    $record->update(['agenda_published_at' => now()]);
                    Notification::make()->title('Members can see the agenda in the app')->success()->send();
                }),
            Action::make('unpublishAgenda')
                ->label('Hide agenda')
                ->icon(Heroicon::EyeSlash)
                ->color('gray')
                ->visible(fn (GeneralMeeting $record) => $record->agenda_published_at !== null)
                ->authorize(fn (GeneralMeeting $record) => auth()->user()->can('update', $record))
                ->requiresConfirmation()
                ->action(fn (GeneralMeeting $record) => $record->update(['agenda_published_at' => null])),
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
