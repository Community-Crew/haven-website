<?php

namespace App\Models;

use App\Enums\BallotMethod;
use App\Enums\BallotOutcome;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One vote on an agenda item: the first one, a revote (art. 17.2) or an
 * election round (art. 17.5). Who could vote is frozen when it opens; the
 * room's numbers are recorded when it closes, and votes sent in advance
 * by mail are added on top (see GeneralMeetingVotingService::totals()).
 */
class GeneralMeetingBallot extends Model
{
    use Auditable;

    protected $fillable = [
        'agenda_item_id',
        'round',
        'method',
        'is_secret',
        'candidate_ids',
        'slots',
        'eligible_votes',
        'present_members',
        'represented_members',
        'members_total',
        'opened_at',
        'closed_at',
        'room_for',
        'room_against',
        'room_blank',
        'room_invalid',
        'room_candidate_votes',
        'outcome',
        'elected_candidate_id',
        'eliminated_candidate_id',
        'decided_by_lot',
        'recorded_by',
    ];

    protected $casts = [
        'method' => BallotMethod::class,
        'outcome' => BallotOutcome::class,
        'candidate_ids' => 'array',
        'slots' => 'array',
        'is_secret' => 'boolean',
        'room_candidate_votes' => 'array',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'decided_by_lot' => 'boolean',
    ];

    public function agendaItem(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingAgendaItem::class, 'agenda_item_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(GeneralMeetingBallotVote::class, 'ballot_id');
    }

    public function participations(): HasMany
    {
        return $this->hasMany(GeneralMeetingBallotParticipation::class, 'ballot_id');
    }

    public function electedCandidate(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingCandidate::class, 'elected_candidate_id');
    }

    public function eliminatedCandidate(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingCandidate::class, 'eliminated_candidate_id');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
