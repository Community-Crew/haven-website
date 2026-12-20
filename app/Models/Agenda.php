<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Agenda extends Model
{
    use Auditable, HasSlug;

    public $fillable = [
        'name',
        'slug',
        'description',
        'public',
        'organisation_id',
    ];

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug');
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function items(): HasMany
    {
        return $this->hasMany(AgendaItem::class)->orderBy('start_date');
    }

    /**
     * The organisation this agenda is for, if any. Planners limited to
     * their own organisations can only use those organisations' agendas.
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * The agendas $user may put activities in: all of them for a full
     * planner, otherwise their own organisations' agendas. $current (the
     * activity's agenda now) stays allowed, so editing an older activity
     * doesn't fail on it.
     */
    public function scopeUsableBy(Builder $query, User $user, ?int $current = null): Builder
    {
        if (AgendaItem::managesAllOrganisations($user)) {
            return $query;
        }

        return $query->where(fn (Builder $query) => $query
            ->whereIn('organisation_id', AgendaItem::planningOrganisationIdsFor($user))
            ->when($current, fn (Builder $query) => $query->orWhere($query->getModel()->getQualifiedKeyName(), $current)));
    }
}
