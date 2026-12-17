<?php

namespace App\Filament\Widgets\Compact;

use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Support\AdminUi;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/**
 * The last few entries of the activity log, for a sense of what other
 * admins (and the system) have been doing.
 */
class RecentActivity extends Widget
{
    protected static ?int $sort = 5;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.compact.recent-activity';

    protected int|string|array $columnSpan = 'full';

    public const LIMIT = 8;

    public static function canView(): bool
    {
        return AdminUi::isCompact() && ActivityLogResource::canViewAny();
    }

    /**
     * @return Collection<int, Activity>
     */
    public function getEntries(): Collection
    {
        return Activity::query()
            ->with('causer')
            ->latest('id')
            ->limit(self::LIMIT)
            ->get();
    }

    public function getEntryUrl(Activity $activity): string
    {
        return ActivityLogResource::getUrl('view', ['record' => $activity]);
    }

    public function getIndexUrl(): string
    {
        return ActivityLogResource::getUrl('index');
    }
}
