<?php

namespace App\Filament\Pages;

use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Resources\ReservationChecks\Pages\ReviewReservationChecks;
use App\Filament\Resources\ReservationChecks\ReservationCheckResource;
use App\Filament\Resources\Reservations\Pages\ReservationAgenda;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\Users\Pages\VerifyMembers;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminUi;
use App\Filament\Widgets\Compact\KeyFigures;
use App\Filament\Widgets\Compact\NeedsAttention;
use App\Filament\Widgets\Compact\RecentActivity;
use App\Filament\Widgets\Compact\UpcomingActivities;
use App\Filament\Widgets\Compact\UpcomingBookings;
use Filament\Actions\Action;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

/**
 * The classic look keeps the stock dashboard with every panel widget. The
 * compact one (AdminUi) swaps in its own layout: a greeting with shortcuts,
 * one strip of key figures, then a work list - what needs a decision next
 * to what's coming up.
 */
class Dashboard extends BaseDashboard
{
    /**
     * Only shown in the compact layout; they gate themselves on the
     * resources they summarise instead of on widget permissions.
     */
    public const COMPACT_WIDGETS = [
        KeyFigures::class,
        UpcomingBookings::class,
        NeedsAttention::class,
        UpcomingActivities::class,
        RecentActivity::class,
    ];

    public function getWidgets(): array
    {
        if (AdminUi::isCompact()) {
            return self::COMPACT_WIDGETS;
        }

        return array_values(array_filter(
            parent::getWidgets(),
            fn ($widget): bool => ! in_array($widget, self::COMPACT_WIDGETS, true),
        ));
    }

    /**
     * Compact: the figures strip, then two columns that each stack on their
     * own - so a short list on one side doesn't leave a hole under it, as
     * it would in one shared grid. A side the admin may see nothing of
     * drops out and the other takes the full width.
     */
    public function content(Schema $schema): Schema
    {
        if (! AdminUi::isCompact()) {
            return parent::content($schema);
        }

        $main = $this->getWidgetsSchemaComponents([UpcomingBookings::class, UpcomingActivities::class]);
        $side = $this->getWidgetsSchemaComponents([NeedsAttention::class, RecentActivity::class]);

        return $schema
            ->components([
                ...$this->getWidgetsSchemaComponents([KeyFigures::class]),
                Grid::make(['default' => 1, 'lg' => 3])
                    ->schema(array_values(array_filter([
                        $main ? Group::make($main)
                            ->columnSpan(['default' => 1, 'lg' => $side ? 2 : 3]) : null,
                        $side ? Group::make($side)
                            ->columnSpan(['default' => 1, 'lg' => $main ? 1 : 3]) : null,
                    ])))
                    ->extraAttributes(['class' => 'haven-dashboard-columns']),
            ]);
    }

    public function getHeading(): string|Htmlable
    {
        if (! AdminUi::isCompact()) {
            return parent::getHeading();
        }

        $hour = now()->hour;
        $greeting = match (true) {
            $hour < 6 => 'Good night',
            $hour < 12 => 'Good morning',
            $hour < 18 => 'Good afternoon',
            default => 'Good evening',
        };

        $name = Str::before((string) auth()->user()?->name, ' ');

        return filled($name) ? "{$greeting}, {$name}" : $greeting;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return AdminUi::isCompact() ? now()->isoFormat('dddd D MMMM YYYY') : parent::getSubheading();
    }

    protected function getHeaderActions(): array
    {
        if (! AdminUi::isCompact()) {
            return [];
        }

        return [
            Action::make('reviewPhotos')
                ->label('Review photos')
                ->icon('heroicon-m-camera')
                ->color('gray')
                ->size('sm')
                ->url(fn (): string => ReservationCheckResource::getUrl('review'))
                ->visible(fn (): bool => ReviewReservationChecks::canAccess()),
            Action::make('verifyMembers')
                ->label('Verify members')
                ->icon('heroicon-m-identification')
                ->color('gray')
                ->size('sm')
                ->url(fn (): string => UserResource::getUrl('verify'))
                ->visible(fn (): bool => VerifyMembers::canAccess()),
            Action::make('checkPass')
                ->label('Check pass')
                ->icon('heroicon-m-qr-code')
                ->color('gray')
                ->size('sm')
                ->url(fn (): string => CheckMemberCard::getUrl())
                ->visible(fn (): bool => CheckMemberCard::canAccess()),
            Action::make('agenda')
                ->label('Room agenda')
                ->icon('heroicon-m-calendar-days')
                ->color('gray')
                ->size('sm')
                ->url(fn (): string => ReservationResource::getUrl('index'))
                ->visible(fn (): bool => ReservationAgenda::canAccess()),
            Action::make('newActivity')
                ->label('New activity')
                ->icon('heroicon-m-plus')
                ->size('sm')
                ->url(fn (): string => AgendaItemResource::getUrl('create'))
                ->visible(fn (): bool => AgendaItemResource::canCreate()),
        ];
    }
}
