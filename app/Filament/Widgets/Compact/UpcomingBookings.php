<?php

namespace App\Filament\Widgets\Compact;

use App\Enums\ReservationStatus;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Support\AdminUi;
use App\Models\Reservation;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * What's on in the rooms next: approved and still-pending bookings that
 * haven't ended yet, so a pending one about to start stands out.
 */
class UpcomingBookings extends TableWidget
{
    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    protected static ?string $heading = 'Coming up in the rooms';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return AdminUi::isCompact() && ReservationResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Reservation::query()
                    ->with(['room', 'user'])
                    ->whereIn('status', [ReservationStatus::APPROVED, ReservationStatus::PENDING])
                    ->where('end_at', '>=', now())
                    ->orderBy('start_at')
            )
            ->columns([
                TextColumn::make('start_at')
                    ->label('When')
                    ->dateTime('D d M, H:i')
                    ->description(fn (Reservation $record): string => 'until '.$record->end_at->copy()->setTimezone(FilamentTimezone::get())->format('H:i')),
                TextColumn::make('room.name')
                    ->label('Room'),
                TextColumn::make('name')
                    ->label('Booking')
                    ->limit(40)
                    ->description(fn (Reservation $record): ?string => $record->user?->name),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn ($state) => $state->getColor()),
            ])
            ->recordUrl(fn (Reservation $record): string => ReservationResource::getUrl('view', ['record' => $record]))
            ->paginated([8])
            ->emptyStateHeading('Nothing booked')
            ->emptyStateIcon('heroicon-o-calendar');
    }
}
