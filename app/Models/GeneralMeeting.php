<?php

namespace App\Models;

use App\Enums\AttendanceCapacity;
use App\Enums\MembershipStatus;
use App\Traits\Auditable;
use App\Traits\HasStoredDocuments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A general meeting (ALV). Members are checked in and out with their Haven
 * pass (see GeneralMeetingService), others with access are added by hand,
 * proxies and votes sent in advance by mail are recorded by the board, and
 * the minutes are a PDF every member can download in the app.
 */
class GeneralMeeting extends Model
{
    use Auditable, HasStoredDocuments;

    /**
     * Statutes art. 15.4: a member may hold at most two proxies, so cast
     * three votes at most.
     */
    public const DEFAULT_MAX_PROXIES = 2;

    /**
     * Statutes art. 15.6: votes in advance count from the thirtieth day
     * before the meeting.
     */
    public const ADVANCE_VOTING_DAYS = 30;

    public const DEFAULT_REMOTE_CONDITIONS = 'Je kunt ook online meedoen: meld je vanaf een uur voor de start aan in de app. Je volgt de vergadering dan via de videolink in de app, kunt daar het woord vragen, en stemt in de app net als in de zaal.';

    public const DEFAULT_ELECTRONIC_CONDITIONS = 'Je stemt in de Haven-app met je eigen account; dat is hoe we weten dat jij het bent. Stemmen kan alleen als je bij de vergadering bent: in de zaal, gescand bij de deur. Je stemt pas als de voorzitter de stemming over een punt opent; per punt stem je één keer, en ook voor wie jou gemachtigd heeft. Werkt de app niet, meld het dan direct bij het bestuur: dan stem je op papier.';

    public const MINUTES_DIRECTORY = 'general-meeting-minutes';

    public const DOCUMENTS_DIRECTORY = 'general-meeting-documents';

    /**
     * @var array<string, string>
     */
    protected array $storedDocuments = ['minutes_path' => 'minutes_name'];

    protected $attributes = [
        'max_proxies_per_member' => self::DEFAULT_MAX_PROXIES,
        'advance_voting_open' => false,
    ];

    protected $fillable = [
        'title',
        'starts_at',
        'location',
        'max_proxies_per_member',
        'advance_voting_open',
        'advance_voting_email',
        'electronic_voting_open',
        'electronic_voting_conditions',
        'remote_attendance_open',
        'electronic_stream_url',
        'agenda_published_at',
        'minutes_path',
        'minutes_name',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'max_proxies_per_member' => 'integer',
        'advance_voting_open' => 'boolean',
        'agenda_published_at' => 'datetime',
        'electronic_voting_open' => 'boolean',
        'remote_attendance_open' => 'boolean',
    ];

    public function attendances(): HasMany
    {
        return $this->hasMany(GeneralMeetingAttendance::class);
    }

    public function proxies(): HasMany
    {
        return $this->hasMany(GeneralMeetingProxy::class);
    }

    public function agendaItems(): HasMany
    {
        return $this->hasMany(GeneralMeetingAgendaItem::class)->orderBy('position')->orderBy('id');
    }

    public function advanceVotes(): HasMany
    {
        return $this->hasMany(GeneralMeetingAdvanceVote::class);
    }

    /**
     * Suspended members whose appeal this meeting handles (art. 6.8): they
     * may come in to defend themselves, without a vote.
     */
    public function appeals(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'general_meeting_appeals')->withTimestamps();
    }

    /**
     * Meetings to offer on the scanner: from yesterday on, soonest first.
     */
    public function scopeScannable(Builder $query): Builder
    {
        return $query->where('starts_at', '>=', now()->subDay())->orderBy('starts_at');
    }

    /**
     * The first moment a vote sent in advance counts: the start of the
     * thirtieth day before the meeting.
     */
    public function advanceVotingOpensAt(): Carbon
    {
        return $this->starts_at->copy()->subDays(self::ADVANCE_VOTING_DAYS)->startOfDay();
    }

    /**
     * Ids of the members in the room right now (not guests, not appeals).
     *
     * @return list<int>
     */
    public function presentUserIds(): array
    {
        return $this->attendances()
            ->whereNull('left_at')
            ->where('capacity', AttendanceCapacity::MEMBER)
            ->distinct()
            ->pluck('user_id')
            ->all();
    }

    /**
     * Who's in the room and how many votes there are, right now: members
     * with voting rights who are present, the proxies they hold for members
     * who aren't (someone who comes after all votes themselves), and every
     * vote sent in advance by mail. Those stand once cast (art. 15.6: they
     * count as cast at the meeting, and art. 17.2 keeps them for a revote),
     * also when the member comes after all - then they're one vote, not
     * two: `advance_present` says how many of them are in the room, where
     * they mustn't vote again on what their mail already covers. `others`
     * are the people in the room without a vote.
     *
     * @return array{present: int, others: int, voters: int, proxy_votes: int, advance_votes: int, advance_present: int, votes: int}
     */
    public function tally(): array
    {
        $open = $this->attendances()->whereNull('left_at')->get(['user_id', 'capacity', 'has_voting_rights']);
        $members = $open->where('capacity', AttendanceCapacity::MEMBER);
        $present = $members->pluck('user_id')->unique();
        $voters = $members->where('has_voting_rights', true)->pluck('user_id')->unique();

        $advanceVoters = $this->advanceVotes()->pluck('user_id')->unique();

        $proxyVotes = $this->proxies()
            ->whereIn('proxy_id', $voters)
            ->whereNotIn('grantor_id', $present)
            ->count();

        return [
            'present' => $present->count(),
            'others' => $open->count() - $members->count(),
            'voters' => $voters->count(),
            'proxy_votes' => $proxyVotes,
            'advance_votes' => $advanceVoters->count(),
            'advance_present' => $advanceVoters->intersect($present)->count(),
            'votes' => $voters->merge($advanceVoters)->unique()->count() + $proxyVotes,
        ];
    }

    /**
     * Every member who could vote right now: "the members" in the two
     * thirds that must be present or represented for a statute change
     * (art. 19.3).
     */
    public static function votingMembersCount(): int
    {
        return User::query()
            ->whereHas('memberships', fn ($query) => $query
                ->where('status', MembershipStatus::ACTIVE)
                ->whereNotNull('member_number')
                ->where('has_voting_rights', true))
            ->count();
    }

    /**
     * Members can join from elsewhere through the app - when the board opened
     * that for the meeting, besides voting in the app - from an hour before
     * the start until the end of that day.
     */
    public function remoteAttendanceIsOpen(): bool
    {
        return $this->electronic_voting_open
            && $this->remote_attendance_open
            && now()->between($this->starts_at->copy()->subHour(), $this->starts_at->copy()->endOfDay());
    }

    public function minutesUrl(int $minutes = 15): ?string
    {
        return $this->documentUrl('minutes_path', $minutes);
    }
}
