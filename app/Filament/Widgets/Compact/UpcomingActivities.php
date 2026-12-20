<?php

namespace App\Filament\Widgets\Compact;

use App\Enums\RegistrationStatus;
use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Support\AdminUi;
use App\Models\AgendaItem;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The next activities on the agenda and how sign-ups are going, so a
 * full or empty one is visible before the day itself.
 */
class UpcomingActivities extends TableWidget
{
    protected static ?int $sort = 4;

    protected static bool $isLazy = false;

    protected static ?string $heading = 'Upcoming activities';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return AdminUi::isCompact() && AgendaItemResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                // Through the resource: a planner limited to their own
                // organisations (café Meteor) sees only theirs here too.
                AgendaItemResource::getEloquentQuery()
                    ->where('end_date', '>=', now())
                    ->withCount([
                        'registrations as registered_count' => fn ($query) => $query->where('status', RegistrationStatus::REGISTERED),
                        'registrations as waitlisted_count' => fn ($query) => $query->where('status', RegistrationStatus::WAITLISTED),
                    ])
                    ->orderBy('start_date')
            )
            ->columns([
                TextColumn::make('start_date')
                    ->label('When')
                    ->dateTime('D d M, H:i'),
                TextColumn::make('title')
                    ->label('Activity')
                    ->limit(48),
                TextColumn::make('sign_ups')
                    ->label('Sign-ups')
                    ->state(fn (AgendaItem $record): ?string => $record->registration_enabled
                        ? $record->registered_count.($record->capacity !== null ? ' / '.$record->capacity : '')
                        : null)
                    ->description(fn (AgendaItem $record): ?string => $record->waitlisted_count > 0
                        ? $record->waitlisted_count.' waiting'
                        : null)
                    ->color(fn (AgendaItem $record): ?string => $record->capacity !== null && $record->registered_count >= $record->capacity ? 'danger' : null)
                    ->placeholder('no sign-up'),
            ])
            ->recordUrl(fn (AgendaItem $record): string => AgendaItemResource::getUrl('view', ['record' => $record]))
            ->paginated([5])
            ->emptyStateHeading('Nothing on the agenda')
            ->emptyStateIcon('heroicon-o-sparkles');
    }
}
