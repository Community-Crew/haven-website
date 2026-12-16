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
