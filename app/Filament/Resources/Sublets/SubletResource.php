<?php

namespace App\Filament\Resources\Sublets;

use App\Enums\SubletEndReason;
use App\Filament\Resources\Sublets\Pages\ListSublets;
use App\Models\Sublet;
use App\Services\ResidentOffboardingService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Residents create sublets themselves in the app (that's their OK); the
 * board sees them here, can create one for a resident who agreed, and can
 * end one early. Reached from the
 * "Sublets" button on Members & users rather than its own sidebar entry.
 */
class SubletResource extends Resource
{
    protected static ?string $model = Sublet::class;

    protected static ?string $navigationLabel = 'Sublets';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['unit', 'resident', 'subletter', 'createdBy']))
            ->defaultSort('starts_on', 'desc')
            ->columns([
                TextColumn::make('unit.name')
                    ->label('Unit'),
                TextColumn::make('resident.name')
                    ->label('Resident')
                    ->searchable(),
                TextColumn::make('subletter.name')
                    ->label('Subletter')
                    ->placeholder('Code not used yet')
                    ->searchable(),
                TextColumn::make('code')
                    ->state(fn (Sublet $record): ?string => $record->isOpen() && $record->subletter_id === null ? $record->code : null)
                    ->placeholder('-')
                    ->fontFamily('mono')
                    ->copyable(),
                TextColumn::make('starts_on')
                    ->label('From')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('ends_on')
                    ->label('Until')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('status')
                    ->state(fn (Sublet $record): string => $record->status())
                    ->description(fn (Sublet $record): ?string => $record->end_reason?->getLabel())
                    ->badge()
                    ->color(fn (Sublet $record): string => match (true) {
                        ! $record->isOpen() => 'gray',
                        $record->subletter_id !== null && $record->hasStarted() => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('createdBy.name')
                    ->label('Created by')
                    ->placeholder('Resident, in the app')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('open')
                    ->label('Status')
                    ->trueLabel('Open')
                    ->falseLabel('Ended')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query) => $query->open(),
                        false: fn (Builder $query) => $query->whereNotNull('ended_at'),
                    ),
            ])
            ->recordActions([
                Action::make('end')
                    ->label('End now')
                    ->icon('heroicon-m-stop-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('End this sublet now?')
                    ->modalDescription(fn (Sublet $record): string => $record->subletter
                        ? "{$record->subletter->name} loses access and gets the move-out email; {$record->resident->name}'s access comes back."
                        : 'The code can no longer be used.')
                    ->authorize('update')
                    ->visible(fn (Sublet $record) => $record->isOpen())
                    ->action(function (Sublet $record, ResidentOffboardingService $offboarding) {
                        $offboarding->endSublet($record, SubletEndReason::ENDED_BY_BOARD);

                        Notification::make()->title('Sublet ended')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSublets::route('/'),
        ];
    }
}
