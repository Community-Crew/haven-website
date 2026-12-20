<?php

namespace App\Models;

use App\Enums\RegistrationAudience;
use App\Services\ActivityRegistrationService;
use App\Traits\Auditable;
use App\Traits\HasCoverMedia;
use App\Traits\HasMediaAttachments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class AgendaItem extends Model
{
    use Auditable, HasCoverMedia, HasMediaAttachments, HasSlug, softDeletes;

    public $timestamps = true;

    protected $fillable = [
        'title',
        'description',
        'short_description',
        'image_path',
        'slug',
        'start_date',
        'end_date',
        'user_id',
        'organisation_id',
        'agenda_id',
        'registration_enabled',
        'registration_audience',
        'capacity',
        'registration_deadline',
        'registration_questions',
        'series_id',
    ];

    /**
     * Lets someone plan activities for every organisation. Without it, a
     * planner only sees and changes those of the organisations they belong
     * to - see scopeManageableBy().
     */
    public const MANAGE_ALL_PERMISSION = 'ManageAllOrganisations:AgendaItem';

    // start_date/end_date stay uncast: the API has always sent them as
    // "Y-m-d H:i:s" in app time, and the app parses that format.
    protected $casts = [
        'registration_enabled' => 'boolean',
        'registration_audience' => RegistrationAudience::class,
        'capacity' => 'integer',
        'registration_deadline' => 'datetime',
        'registration_questions' => 'array',
    ];

    /**
     * Rich-text columns scanned by HasMediaAttachments to keep this record's
     * "attachments" media links in sync with the files it embeds.
     */
    protected array $mediaAttachmentColumns = ['description'];

    /**
     * Media collection name for this model's cover image - see HasCoverMedia
     * and MediaCoverPicker.
     */
    protected string $coverMediaCollection = 'agenda-items-cover';

    protected $appends = ['image_url'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function agenda(): BelongsTo
    {
        return $this->belongsTo(Agenda::class);
    }

    protected static function booted(): void
    {
        // Only the title and times are required in the admin: the app still
        // gets a description (empty) and a one-line summary (from the
        // description, or the title).
        static::saving(function (AgendaItem $item) {
            $item->description ??= '';

            if (blank($item->short_description)) {
                $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], ' ', $item->description)))));
                $item->short_description = Str::limit($text !== '' ? $text : $item->title, 250);
            }
        });

        // A higher (or no) limit frees spots for the waiting list.
        static::updated(function (AgendaItem $item) {
            if ($item->wasChanged(['capacity', 'registration_enabled'])) {
                app(ActivityRegistrationService::class)->promoteFromWaitlist($item);
            }
        });
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(AgendaItemRegistration::class);
    }

    /**
     * Signing up (and joining the waiting list) closes at the deadline, or
     * when the activity starts.
     */
    public function isRegistrationOpen(): bool
    {
        return $this->registration_enabled
            && $this->startsAt()->isFuture()
            && ! $this->registration_deadline?->isPast();
    }

    /**
     * The questions asked on signing up, normalized.
     *
     * @return list<array{id: string, label: string, type: 'short'|'long'|'choice'|'boolean', options: list<string>, required: bool, show_at_check_in: bool}>
     */
    public function questions(): array
    {
        return collect($this->registration_questions ?? [])
            ->filter(fn ($question) => filled($question['id'] ?? null) && filled($question['label'] ?? null))
            ->map(fn ($question) => [
                'id' => (string) $question['id'],
                'label' => (string) $question['label'],
                'type' => in_array($question['type'] ?? null, ['short', 'long', 'choice', 'boolean'], true) ? $question['type'] : 'short',
                'options' => array_values(array_filter(array_map('strval', (array) ($question['options'] ?? [])), 'filled')),
                'required' => (bool) ($question['required'] ?? false),
                // On unless switched off: the door usually needs a diet or an allergy.
                'show_at_check_in' => (bool) ($question['show_at_check_in'] ?? true),
            ])
            ->values()
            ->all();
    }

    /**
     * The organiser, or a member of the organising commission: they run the
     * door and see the answers for this activity, without any wider rights.
     */
    public function isOrganisedBy(User $user): bool
    {
        return $this->user_id === $user->id
            || ($this->organisation_id && $user->organisations()->whereKey($this->organisation_id)->exists());
    }

    /**
     * The organisations $user plans activities for: those they actively hold
     * a board position in, plus those they're a member of.
     *
     * @return list<int>
     */
    public static function planningOrganisationIdsFor(User $user): array
    {
        // Asked for every row's actions in a table: once per request.
        return once(fn () => BoardPositionAssignment::query()
            ->where('user_id', $user->id)
            ->whereNull('ended_at')
            ->join('board_positions', 'board_positions.id', '=', 'board_position_assignments.board_position_id')
            ->whereNotNull('board_positions.organisation_id')
            ->pluck('board_positions.organisation_id')
            ->merge($user->organisations()->pluck('organisations.id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all());
    }

    public static function managesAllOrganisations(User $user): bool
    {
        return $user->can(self::MANAGE_ALL_PERMISSION);
    }

    /**
     * Limits the query to what $user may plan: everything with the manage-all
     * permission, otherwise only their own organisations' activities.
     */
    public function scopeManageableBy(Builder $query, User $user): Builder
    {
        if (self::managesAllOrganisations($user)) {
            return $query;
        }

        return $query->whereIn($query->qualifyColumn('organisation_id'), self::planningOrganisationIdsFor($user));
    }

    public function isManageableBy(User $user): bool
    {
        return self::managesAllOrganisations($user)
            || in_array((int) $this->organisation_id, self::planningOrganisationIdsFor($user), true);
    }

    /**
     * The later activities of this one's series, this one excluded.
     */
    public function followingInSeries(): Builder
    {
        return static::query()
            ->where('series_id', $this->series_id)
            ->whereKeyNot($this->getKey())
            ->where('start_date', '>', $this->start_date);
    }

    public function startsAt(): Carbon
    {
        return Carbon::parse($this->start_date);
    }

    public function endsAt(): Carbon
    {
        return Carbon::parse($this->end_date);
    }

    /**
     * Null when there's no limit.
     */
    public function spotsLeft(): ?int
    {
        if ($this->capacity === null) {
            return null;
        }

        return max(0, $this->capacity - $this->registrations()->registered()->count());
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('title')
            ->saveSlugsTo('slug');
    }
}
