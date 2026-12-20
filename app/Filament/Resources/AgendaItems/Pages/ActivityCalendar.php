<?php

namespace App\Filament\Resources\AgendaItems\Pages;

use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Filament\Support\AdminUi;
use App\Models\AgendaItem;
use App\Models\Organisation;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * The activities' landing page: a calendar instead of a table. The week
 * view lays activities out by time (like the reservations agenda) and a
 * click on an empty spot starts a new one there; the month view gives the
 * overview. The table (ListAgendaItems) is still there for search, filters
 * and bulk actions.
 *
 * Shows only what the planner may manage (AgendaItemResource's query), so
 * café Meteor's committee sees Meteor's activities.
 */
class ActivityCalendar extends Page
{
    protected static string $resource = AgendaItemResource::class;

    protected string $view = 'filament.resources.agenda-items.pages.activity-calendar';

    protected static ?string $title = 'Activities';

    public const DAY_START_HOUR = 9;

    public const DAY_END_HOUR = 24;

    /**
     * Distinct organisation colours (hues), picked by organisation id.
     */
    protected const HUES = [272, 152, 32, 212, 342, 96, 188, 52, 4, 232];

    /** 'week' or 'month'. */
    #[Url(as: 'view')]
    public string $mode = 'week';

    #[Url]
    public ?string $date = null;

    #[Url(as: 'organisation')]
    public ?int $organisation = null;

    public static function canAccess(array $parameters = []): bool
    {
        return AgendaItemResource::canViewAny();
    }

    public function mount(): void
    {
        $this->mode = in_array($this->mode, ['week', 'month'], true) ? $this->mode : 'week';
        $this->date = $this->day()->toDateString();
    }

    public function getTitle(): string|Htmlable
    {
        return static::$title;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getSubheading(): ?string
    {
        [$from, $until] = $this->range();

        if ($this->mode === 'month') {
            return $this->day()->translatedFormat('F Y');
        }

        $last = $until->copy()->subDay();

        return $from->month === $last->month
            ? $from->format('j').' – '.$last->translatedFormat('j F Y')
            : $from->translatedFormat('j M').' – '.$last->translatedFormat('j M Y');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('list')
                ->label('Table')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->url(AgendaItemResource::getUrl('list'))
                ->hidden(fn (): bool => AdminUi::isCompact()),
            CreateAction::make()
                ->label('New activity')
                ->url(fn (): string => AgendaItemResource::getUrl('create')),
        ];
    }

    public function previous(): void
    {
        $this->date = $this->day()->sub($this->mode === 'month' ? '1 month' : '1 week')->toDateString();
    }

    public function next(): void
    {
        $this->date = $this->day()->add($this->mode === 'month' ? '1 month' : '1 week')->toDateString();
    }

    public function today(): void
    {
        $this->date = now()->toDateString();
    }

    public function showWeek(string $date): void
    {
        $this->mode = 'week';
        $this->date = $date;
    }

    public function canCreate(): bool
    {
        return AgendaItemResource::canCreate();
    }

    public function createUrl(): string
    {
        return AgendaItemResource::getUrl('create');
    }

    /**
     * The organisations in the filter: only worth showing with more than one.
     *
     * @return Collection<int, string>
     */
    public function getOrganisations(): Collection
    {
        return Organisation::query()
            ->whereIn('id', AgendaItemResource::getEloquentQuery()->select('organisation_id'))
            ->orderBy('name')
            ->pluck('name', 'id');
    }

    public function hueFor(?int $organisationId): int
    {
        return self::HUES[(int) $organisationId % count(self::HUES)];
    }

    /**
     * @return array{columns: array<int, array<string, mixed>>, start: int, end: int}
     */
    public function getWeek(): array
    {
        [$from, $until] = $this->range();
        $items = $this->items($from, $until);

        $columns = collect(range(0, 6))->map(function (int $offset) use ($from, $items) {
            $day = $from->copy()->addDays($offset);

            return [
                'key' => $day->toDateString(),
                'label' => $day->translatedFormat('D'),
                'sub' => $day->format('j'),
                'date' => $day,
                'today' => $day->isToday(),
                'items' => $items->filter(fn (AgendaItem $item) => $item->startsAt()->lt($day->copy()->addDay()) && $item->endsAt()->gt($day)),
            ];
        })->all();

        $start = self::DAY_START_HOUR * 60;
        $end = self::DAY_END_HOUR * 60;

        foreach ($columns as $column) {
            foreach ($column['items'] as $item) {
                [$s, $e] = $this->minutesWithin($item, $column['date']);
                $start = min($start, intdiv($s, 60) * 60);
                $end = max($end, (int) ceil($e / 60) * 60);
            }
        }

        foreach ($columns as &$column) {
            $column['blocks'] = $this->layout($column['items'], $column['date'], $start, $end);
            $column['now'] = $column['today'] && ($minutes = now()->hour * 60 + now()->minute) >= $start && $minutes < $end
                ? ($minutes - $start) / ($end - $start) * 100
                : null;
            unset($column['items']);
        }

        return ['columns' => $columns, 'start' => $start, 'end' => $end];
    }

    /**
     * Whole weeks, Monday first, covering the month.
     *
     * @return list<list<array{date: Carbon, key: string, inMonth: bool, today: bool, items: list<array<string, mixed>>}>>
     */
    public function getMonth(): array
    {
        [$from, $until] = $this->range();
        $month = $this->day()->month;
        $items = $this->items($from, $until);
        $weeks = [];

        for ($day = $from->copy(); $day->lt($until); $day->addDay()) {
            $next = $day->copy()->addDay();

            $weeks[intdiv((int) $from->diffInDays($day), 7)][] = [
                'date' => $day->copy(),
                'key' => $day->toDateString(),
                'inMonth' => $day->month === $month,
                'today' => $day->isToday(),
                'items' => $items
                    ->filter(fn (AgendaItem $item) => $item->startsAt()->lt($next) && $item->endsAt()->gt($day))
                    ->map(fn (AgendaItem $item) => $this->block($item, $day))
                    ->values()
                    ->all(),
            ];
        }

        return $weeks;
    }

    /**
     * @return Collection<int, AgendaItem>
     */
    protected function items(Carbon $from, Carbon $until): Collection
    {
        return AgendaItemResource::getEloquentQuery()
            ->with(['organisation:id,name', 'agenda:id,name'])
            ->withCount(['registrations as registered_count' => fn (Builder $query) => $query->registered()])
            ->where('start_date', '<', $until)
            ->where('end_date', '>', $from)
            ->when($this->organisation, fn (Builder $query) => $query->where('organisation_id', $this->organisation))
            ->orderBy('start_date')
            ->get();
    }

    /**
     * Positioned blocks for one day column. Overlapping activities form a
     * cluster; each gets the lowest free lane, and the whole cluster is split
     * into as many lanes as it needed.
     *
     * @param  Collection<int, AgendaItem>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function layout(Collection $items, Carbon $day, int $start, int $end): array
    {
        $blocks = [];
        $cluster = [];
        $clusterEnd = -1;
        $laneEnds = [];

        $close = function () use (&$cluster, &$blocks, &$laneEnds) {
            foreach ($cluster as $index) {
                $blocks[$index]['lanes'] = count($laneEnds);
            }

            $cluster = [];
            $laneEnds = [];
        };

        foreach ($items->sortBy('start_date')->values() as $item) {
            [$s, $e] = $this->minutesWithin($item, $day);

            if ($s >= $clusterEnd) {
                $close();
            }

            $lane = collect($laneEnds)->search(fn (int $laneEnd) => $laneEnd <= $s);
            $lane = $lane === false ? count($laneEnds) : $lane;
            $laneEnds[$lane] = $e;
            $clusterEnd = max($clusterEnd, $e);

            $cluster[] = count($blocks);
            $blocks[] = [
                ...$this->block($item, $day),
                'top' => ($s - $start) / ($end - $start) * 100,
                'height' => max(($e - $s) / ($end - $start) * 100, 2.5),
                'lane' => $lane,
                'lanes' => 1,
            ];
        }

        $close();

        return $blocks;
    }

    /**
     * @return array<string, mixed>
     */
    protected function block(AgendaItem $item, Carbon $day): array
    {
        $user = Auth::user();
        [, $e] = $this->minutesWithin($item, $day);

        return [
            'item' => $item,
            'hue' => $this->hueFor($item->organisation_id),
            'time' => sprintf('%s – %s', $item->startsAt()->format('H:i'), $e >= 1440 && ! $item->endsAt()->isSameDay($day) ? '…' : $item->endsAt()->format('H:i')),
            'url' => $user?->can('update', $item)
                ? AgendaItemResource::getUrl('edit', ['record' => $item])
                : AgendaItemResource::getUrl('view', ['record' => $item]),
            'signups' => $item->registration_enabled
                ? $item->registered_count.($item->capacity ? '/'.$item->capacity : '')
                : null,
            'series' => filled($item->series_id),
        ];
    }

    /**
     * The activity's start and end as minutes into $day, clipped to that day.
     *
     * @return array{int, int}
     */
    protected function minutesWithin(AgendaItem $item, Carbon $day): array
    {
        $dayStart = $day->copy()->startOfDay();
        $s = (int) max(0, $dayStart->diffInMinutes($item->startsAt(), false));
        $e = (int) min(1440, $dayStart->diffInMinutes($item->endsAt(), false));

        return [$s, max($e, $s + 30)];
    }

    /**
     * @return array{Carbon, Carbon} start inclusive, end exclusive
     */
    protected function range(): array
    {
        $day = $this->day();

        return $this->mode === 'month'
            ? [$day->copy()->startOfMonth()->startOfWeek(), $day->copy()->endOfMonth()->endOfWeek()->addDay()->startOfDay()]
            : [$day->copy()->startOfWeek(), $day->copy()->startOfWeek()->addWeek()];
    }

    protected function day(): Carbon
    {
        try {
            return $this->date ? Carbon::parse($this->date)->startOfDay() : now()->startOfDay();
        } catch (\Throwable) {
            return now()->startOfDay();
        }
    }
}
