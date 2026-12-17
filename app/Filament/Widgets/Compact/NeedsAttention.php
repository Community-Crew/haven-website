<?php

namespace App\Filament\Widgets\Compact;

use App\Enums\CheckType;
use App\Enums\CheckVerificationStatus;
use App\Enums\ReservationStatus;
use App\Filament\Resources\ReservationChecks\Pages\ReviewReservationChecks;
use App\Filament\Resources\ReservationChecks\ReservationCheckResource;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\Units\UnitResource;
use App\Filament\Resources\Users\Pages\VerifyMembers;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminUi;
use App\Filament\Widgets\PendingActionsOverview;
use App\Models\Membership;
use App\Models\Reservation;
use App\Models\ReservationCheck;
use App\Models\Unit;
use Filament\Widgets\Widget;

/**
 * The compact dashboard's to-do list: only the things waiting on an admin,
 * busiest first, each linking straight to where it gets handled. An empty
 * list means there's nothing to do.
 */
class NeedsAttention extends Widget
{
    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.compact.needs-attention';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return AdminUi::isCompact();
    }

    /**
     * @return list<array{label: string, hint: ?string, count: int, color: string, icon: string, url: string}>
     */
    public function getItems(): array
    {
        $items = [];

        if (ReviewReservationChecks::canAccess()) {
            $pending = ReservationCheck::query()->where('verification_status', CheckVerificationStatus::PENDING);
            $flagged = (clone $pending)->whereNotNull('flag_reason')->count();

            $items[] = [
                'label' => 'Check-in/out photos to review',
                'hint' => $flagged > 0 ? "{$flagged} flagged" : null,
                'count' => $pending->count(),
                'color' => $flagged > 0 ? 'danger' : 'warning',
                'icon' => 'heroicon-m-camera',
                'url' => ReservationCheckResource::getUrl('review'),
            ];
        }

        if (ReservationResource::canViewAny()) {
            $items[] = [
                'label' => 'Reservations awaiting approval',
                'hint' => null,
                'count' => Reservation::query()->where('status', ReservationStatus::PENDING)->count(),
                'color' => 'warning',
                'icon' => 'heroicon-m-clock',
                'url' => ReservationResource::getUrl('list', ['filters' => ['status' => ['value' => 'pending']]]),
            ];
        }

        if (VerifyMembers::canAccess()) {
            $items[] = [
                'label' => 'Membership applications to verify',
                'hint' => 'documents accepted',
                'count' => Membership::readyForReview()->count(),
                'color' => 'warning',
                'icon' => 'heroicon-m-identification',
                'url' => UserResource::getUrl('verify'),
            ];
        }

        if (ReservationCheckResource::canViewAny()) {
            // reviewed_by IS NULL: rejected by AutoRejectMissedCheckouts,
            // not by an admin who already looked at it.
            $items[] = [
                'label' => 'Missed check-outs',
                'hint' => 'last '.PendingActionsOverview::RECENT_DAYS.' days, auto-rejected',
                'count' => ReservationCheck::query()
                    ->where('type', CheckType::CHECK_OUT)
                    ->where('verification_status', CheckVerificationStatus::REJECTED)
                    ->whereNull('reviewed_by')
                    ->where('created_at', '>=', now()->subDays(PendingActionsOverview::RECENT_DAYS))
                    ->count(),
                'color' => 'danger',
                'icon' => 'heroicon-m-exclamation-triangle',
                'url' => ReservationCheckResource::getUrl('index'),
            ];
        }

        if (UnitResource::canViewAny()) {
            $items[] = [
                'label' => 'Over-registered units',
                'hint' => 'more residents than places',
                'count' => Unit::query()->overRegistered()->count(),
                'color' => 'danger',
                'icon' => 'heroicon-m-home',
                'url' => UnitResource::getUrl('index', ['filters' => ['occupancy_status' => ['values' => ['over']]]]),
            ];
        }

        $items = array_values(array_filter($items, fn (array $item): bool => $item['count'] > 0));

        usort($items, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $items;
    }
}
