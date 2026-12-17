<?php

namespace App\Filament\Widgets\Compact;

use App\Enums\MembershipStatus;
use App\Enums\ReservationStatus;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\SentEmails\SentEmailResource;
use App\Filament\Resources\Units\UnitResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminUi;
use App\Models\Membership;
use App\Models\Reservation;
use App\Models\SentEmail;
use App\Models\Unit;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * One strip of numbers for the compact dashboard. Each figure only shows
 * for admins who may open the resource behind it.
 */
class KeyFigures extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return AdminUi::isCompact() && (
            MembershipResource::canViewAny()
            || UserResource::canViewAny()
            || UnitResource::canViewAny()
            || ReservationResource::canViewAny()
            || SentEmailResource::canViewAny()
        );
    }

    protected function getColumns(): int|array
    {
        return ['default' => 2, 'md' => 3, 'xl' => max(1, count($this->getCachedStats()))];
    }

    protected function getStats(): array
    {
        $stats = [];

        if (MembershipResource::canViewAny()) {
            $pending = Membership::query()->where('status', MembershipStatus::PENDING)->count();

            $stats[] = Stat::make('Active members', Membership::query()->where('status', MembershipStatus::ACTIVE)->count())
                ->description($pending > 0 ? "{$pending} pending" : 'none pending')
                ->color($pending > 0 ? 'warning' : 'gray')
                ->url(MembershipResource::getUrl('index'));
        }

        if (UserResource::canViewAny()) {
            $stats[] = Stat::make('Accounts', User::query()->count())
                ->description(User::query()->whereNotNull('unit_id')->count().' with a unit')
                ->url(UserResource::getUrl('index'));
        }

        if (UnitResource::canViewAny()) {
            $over = Unit::query()->overRegistered()->count();

            $stats[] = Stat::make('Units', Unit::query()->count())
                ->description($over > 0 ? "{$over} over-registered" : 'none over-registered')
                ->color($over > 0 ? 'danger' : 'gray')
                ->url(UnitResource::getUrl('index'));
        }

        if (ReservationResource::canViewAny()) {
            $stats[] = Stat::make('Bookings, next 7 days', Reservation::query()
                ->where('status', ReservationStatus::APPROVED)
                ->whereBetween('start_at', [now(), now()->addDays(7)])
                ->count())
                ->description(Reservation::query()
                    ->where('status', ReservationStatus::APPROVED)
                    ->whereBetween('start_at', [now()->startOfDay(), now()->endOfDay()])
                    ->count().' today')
                ->url(ReservationResource::getUrl('index'));
        }

        if (SentEmailResource::canViewAny()) {
            $stats[] = Stat::make('Mail sent today', SentEmail::query()->whereDate('sent_at', today())->count())
                ->description(SentEmail::query()->where('sent_at', '>=', now()->startOfWeek())->count().' this week')
                ->url(SentEmailResource::getUrl('index'));
        }

        return $stats;
    }
}
