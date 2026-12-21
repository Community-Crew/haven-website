<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A weekly or monthly agenda export: which agendas and organisations go in
 * (none chosen = every public agenda) and who gets it mailed.
 */
class AgendaExport extends Model
{
    use Auditable;

    public const WEEK = 'week';

    public const MONTH = 'month';

    protected $fillable = [
        'name',
        'period',
        'locale',
        'agenda_ids',
        'organisation_ids',
        'recipients',
        'include_announcements',
        'is_active',
    ];

    // The column defaults, also on a model made before it's read back.
    protected $attributes = [
        'include_announcements' => true,
    ];

    protected $casts = [
        'agenda_ids' => 'array',
        'organisation_ids' => 'array',
        'recipients' => 'array',
        'is_active' => 'boolean',
        'include_announcements' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Through the models, so each run's files go too (the database
        // cascade alone would leave them on disk).
        static::deleting(fn (AgendaExport $export) => $export->runs()->get()->each->delete());
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AgendaExportRun::class)->latest('period_start');
    }

    /**
     * The period after the one $now is in: next Monday to Sunday, or the
     * whole next month. Exports are made ahead, to print and post in time.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function nextPeriod(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();

        return $this->period === self::MONTH
            ? $this->periodStarting($now->addMonthNoOverflow()->startOfMonth())
            : $this->periodStarting($now->addWeek()->startOfWeek());
    }

    /**
     * The period this export covers that contains $date.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function periodStarting(Carbon $date): array
    {
        $start = $this->period === self::MONTH ? $date->copy()->startOfMonth() : $date->copy()->startOfWeek();
        $end = $this->period === self::MONTH ? $start->copy()->endOfMonth() : $start->copy()->endOfWeek();

        return [$start->startOfDay(), $end->endOfDay()];
    }

    /**
     * The activities in [$start, $end] that belong in this export.
     */
    public function items(Carbon $start, Carbon $end): Builder
    {
        return AgendaItem::query()
            ->with(['agenda:id,name', 'organisation:id,name'])
            ->where('start_date', '<=', $end)
            ->where('end_date', '>=', $start)
            ->when(
                filled($this->agenda_ids),
                fn (Builder $query) => $query->whereIn('agenda_id', $this->agenda_ids),
                fn (Builder $query) => $query->whereHas('agenda', fn (Builder $query) => $query->where('public', true)),
            )
            ->when(filled($this->organisation_ids), fn (Builder $query) => $query->whereIn('organisation_id', $this->organisation_ids))
            ->orderBy('start_date')
            ->orderBy('id');
    }
}
