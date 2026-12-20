<?php

namespace App\Services;

use App\Models\AgendaItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Repeating and copying activities. A series is just activities sharing a
 * series_id: every date is a full activity of its own (own sign-ups, own
 * check-in), and a change can be carried over to the dates after it.
 */
class ActivitySeriesService
{
    /**
     * What a copy never takes over: its own identity, dates and series.
     */
    private const NOT_COPIED = ['id', 'slug', 'series_id', 'start_date', 'end_date', 'created_at', 'updated_at', 'deleted_at'];

    /**
     * Turns $first into the first date of a series and creates the others,
     * one for each start in $starts after the first.
     *
     * @param  list<Carbon>  $starts
     * @return Collection<int, AgendaItem> the dates created after $first
     */
    public function repeat(AgendaItem $first, array $starts): Collection
    {
        $starts = array_values(array_filter($starts, fn (Carbon $start) => $start->gt($first->startsAt())));

        if ($starts === []) {
            return collect();
        }

        return DB::transaction(function () use ($first, $starts) {
            $first->forceFill(['series_id' => $first->series_id ?? (string) Str::uuid()])->saveQuietly();

            return collect($starts)->map(fn (Carbon $start) => $this->copy($first, $start, $first->series_id));
        });
    }

    /**
     * A one-off copy of $item starting at $start, same length. Sign-ups
     * aren't copied.
     */
    public function duplicate(AgendaItem $item, Carbon $start): AgendaItem
    {
        return $this->copy($item, $start, null);
    }

    /**
     * Carries $item's current details over to the later dates of its series.
     * A moved start or a new length moves those along by the same amount;
     * each keeps its own date otherwise.
     *
     * @param  array{start_date: string, end_date: string}  $before  $item's times before the change
     * @return int how many dates were changed
     */
    public function applyToFollowing(AgendaItem $item, array $before): int
    {
        if (! $item->series_id) {
            return 0;
        }

        $shift = (int) Carbon::parse($before['start_date'])->diffInMinutes($item->startsAt(), false);
        $length = (int) $item->startsAt()->diffInMinutes($item->endsAt());
        $details = $this->details($item);
        $cover = $item->coverMedia()?->id;

        // The original start: if it moved later, "following" still means
        // after where it was.
        $following = AgendaItem::query()
            ->where('series_id', $item->series_id)
            ->whereKeyNot($item->getKey())
            ->where('start_date', '>', $before['start_date'])
            ->get();

        DB::transaction(function () use ($following, $shift, $length, $details, $cover, $item) {
            foreach ($following as $later) {
                $start = $later->startsAt()->addMinutes($shift);

                $later->fill([
                    ...$details,
                    'start_date' => $start->format('Y-m-d H:i:s'),
                    'end_date' => $start->copy()->addMinutes($length)->format('Y-m-d H:i:s'),
                    'registration_deadline' => $this->deadlineFor($item, $start),
                ])->save();

                $later->syncMediaCollection($item->getCoverMediaCollection(), $cover ? [$cover] : []);
            }
        });

        return $following->count();
    }

    /**
     * Deletes the dates of $item's series after it (soft, like a single
     * delete).
     */
    public function deleteFollowing(AgendaItem $item): int
    {
        if (! $item->series_id) {
            return 0;
        }

        return $item->followingInSeries()->get()->each->delete()->count();
    }

    protected function copy(AgendaItem $item, Carbon $start, ?string $seriesId): AgendaItem
    {
        $length = (int) $item->startsAt()->diffInMinutes($item->endsAt());

        $copy = new AgendaItem([
            ...$this->details($item),
            'start_date' => $start->format('Y-m-d H:i:s'),
            'end_date' => $start->copy()->addMinutes($length)->format('Y-m-d H:i:s'),
            'registration_deadline' => $this->deadlineFor($item, $start),
            'series_id' => $seriesId,
        ]);
        $copy->save();

        if ($cover = $item->coverMedia()) {
            $copy->syncMediaCollection($item->getCoverMediaCollection(), [$cover->id]);
        }

        return $copy;
    }

    /**
     * @return array<string, mixed>
     */
    protected function details(AgendaItem $item): array
    {
        return collect($item->getAttributes())
            ->except([...self::NOT_COPIED, 'registration_deadline'])
            ->merge(['registration_questions' => $item->registration_questions])
            ->all();
    }

    /**
     * The deadline the same distance before $start as it is before $item's
     * own start.
     */
    protected function deadlineFor(AgendaItem $item, Carbon $start): ?Carbon
    {
        if (! $item->registration_deadline) {
            return null;
        }

        return $start->copy()->subMinutes((int) $item->registration_deadline->diffInMinutes($item->startsAt()));
    }
}
