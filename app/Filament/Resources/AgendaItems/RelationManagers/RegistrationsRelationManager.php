<?php

namespace App\Filament\Resources\AgendaItems\RelationManagers;

use App\Enums\RegistrationStatus;
use App\Models\AgendaItem;
use App\Models\AgendaItemRegistration;
use App\Services\ActivityRegistrationService;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Who's coming. Sign-ups happen in the app; here the board checks people in
 * by hand (someone without their phone) or cancels a spot, which moves the
 * waiting list up like a cancellation in the app does.
 */
class RegistrationsRelationManager extends RelationManager
{
    protected static string $relationship = 'registrations';

    protected static ?string $title = 'Sign-ups';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof AgendaItem
            && ($ownerRecord->registration_enabled || $ownerRecord->registrations()->exists());
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * @return list<string>
     */
    public static function formatAnswers(AgendaItem $item, AgendaItemRegistration $registration): array
    {
        $answers = $registration->answers ?? [];

        return collect($item->questions())
            ->filter(fn ($question) => array_key_exists($question['id'], $answers))
            ->map(fn ($question) => $question['label'].': '.self::answerText($answers[$question['id']]))
            ->values()
            ->all();
    }

    private static function answerText(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;
    }

    /**
     * Everyone signed up or waiting, with a column per question - for the
     * shopping list or the name tags.
     */
    private function exportCsv(): StreamedResponse
    {
        $item = $this->getOwnerRecord();
        $questions = $item->questions();
        $registrations = $item->registrations()
            ->whereIn('status', [RegistrationStatus::REGISTERED, RegistrationStatus::WAITLISTED])
            ->with('user')
            ->orderByRaw("case status when 'registered' then 0 else 1 end")
            ->orderBy('id')
            ->get();

        return response()->streamDownload(function () use ($questions, $registrations) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Status', 'Signed up', 'Checked in', ...array_column($questions, 'label')]);

            foreach ($registrations as $registration) {
                fputcsv($out, [
                    $registration->user->name,
                    $registration->status->getLabel(),
                    $registration->queued_at?->format('Y-m-d H:i'),
                    $registration->checked_in_at?->format('H:i'),
                    ...array_map(fn ($question) => array_key_exists($question['id'], $registration->answers ?? [])
                        ? self::answerText($registration->answers[$question['id']])
                        : '', $questions),
                ]);
            }

            fclose($out);
        }, Str::slug($item->title).'-sign-ups.csv', ['Content-Type' => 'text/csv']);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('user.name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->defaultSort(fn (Builder $query) => $query
                ->orderByRaw("case status when 'registered' then 0 when 'waitlisted' then 1 else 2 end")
                ->orderBy('id'))
            ->columns([
                TextColumn::make('user.name')
                    ->label('Name')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('queued_at')
                    ->label('Signed up')
                    ->dateTime('d/m/y H:i'),
                TextColumn::make('checked_in_at')
                    ->label('Checked in')
                    ->dateTime('H:i')
                    ->placeholder('-'),
                TextColumn::make('answers')
                    ->label('Answers')
                    ->state(fn (AgendaItemRegistration $record) => self::formatAnswers($this->getOwnerRecord(), $record))
                    ->listWithLineBreaks()
                    ->placeholder('-')
                    ->wrap()
                    ->visible(fn () => $this->getOwnerRecord()->questions() !== []),
            ])
            ->headerActions([
                Action::make('export')
                    ->label('Export CSV')
                    ->icon(Heroicon::ArrowDownTray)
                    ->color('gray')
                    ->action(fn () => $this->exportCsv()),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(RegistrationStatus::class)
                    ->default(null),
            ])
            ->recordActions([
                Action::make('checkIn')
                    ->label('Check in')
                    ->icon(Heroicon::CheckCircle)
                    ->visible(fn (AgendaItemRegistration $record) => $record->status === RegistrationStatus::REGISTERED && ! $record->checked_in_at)
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                    ->action(fn (AgendaItemRegistration $record) => $record->update(['checked_in_at' => now()])),
                Action::make('undoCheckIn')
                    ->label('Undo check-in')
                    ->color('gray')
                    ->visible(fn (AgendaItemRegistration $record) => $record->checked_in_at !== null)
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                    ->action(fn (AgendaItemRegistration $record) => $record->update(['checked_in_at' => null])),
                Action::make('cancel')
                    ->label('Cancel')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Their spot goes to the first on the waiting list, who gets a mail.')
                    ->visible(fn (AgendaItemRegistration $record) => $record->status !== RegistrationStatus::CANCELLED)
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                    ->action(fn (AgendaItemRegistration $record) => app(ActivityRegistrationService::class)->cancel($record)),
            ]);
    }
}
