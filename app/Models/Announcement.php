<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A general announcement from the board, for the days from starts_on to
 * ends_on: a banner above the agenda in the app (in_app) and a block at the
 * top of the agenda exports (in_exports).
 */
class Announcement extends Model
{
    use Auditable;

    public const TITLE_MAX = 80;

    public const BODY_MAX = 280;

    protected $fillable = [
        'title',
        'body',
        'title_en',
        'body_en',
        'starts_on',
        'ends_on',
        'in_app',
        'in_exports',
    ];

    protected $attributes = [
        'in_app' => true,
        'in_exports' => true,
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'in_app' => 'boolean',
        'in_exports' => 'boolean',
    ];

    /**
     * Running at any moment in [$start, $end].
     */
    public function scopeOverlapping(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query
            ->whereDate('starts_on', '<=', $end)
            ->whereDate('ends_on', '>=', $start)
            ->orderBy('starts_on')
            ->orderBy('id');
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->overlapping(now()->startOfDay(), now()->endOfDay());
    }

    /**
     * @return array{title: string, body: ?string}
     */
    public function textFor(string $locale): array
    {
        $english = $locale === 'en' && filled($this->title_en);

        return [
            'title' => $english ? $this->title_en : $this->title,
            'body' => $english ? ($this->body_en ?: $this->body) : $this->body,
        ];
    }
}
