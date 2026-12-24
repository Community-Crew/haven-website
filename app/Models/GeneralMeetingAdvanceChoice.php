<?php

namespace App\Models;

use App\Enums\VoteChoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a mail with votes says about one agenda item: for, against or
 * blank, or a candidate for an election. Counts in every ballot on that
 * item (art. 17.2), and in an election round only while its candidate is
 * still in it.
 */
class GeneralMeetingAdvanceChoice extends Model
{
    protected $fillable = ['advance_vote_id', 'agenda_item_id', 'choice', 'candidate_id'];

    protected $casts = ['choice' => VoteChoice::class];

    public function advanceVote(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingAdvanceVote::class, 'advance_vote_id');
    }

    public function agendaItem(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingAgendaItem::class, 'agenda_item_id');
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingCandidate::class, 'candidate_id');
    }
}
