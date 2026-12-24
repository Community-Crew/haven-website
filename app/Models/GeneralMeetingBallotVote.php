<?php

namespace App\Models;

use App\Enums\VoteChoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One vote in a roll call: $voter's own, or one they cast for a member who
 * gave them a proxy ($onBehalfOf).
 */
class GeneralMeetingBallotVote extends Model
{
    protected $fillable = ['ballot_id', 'voter_id', 'on_behalf_of_id', 'choice', 'candidate_id'];

    protected $casts = ['choice' => VoteChoice::class];

    public function ballot(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingBallot::class, 'ballot_id');
    }

    public function voter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voter_id');
    }

    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of_id');
    }
}
