<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * That a slot (someone's own vote, or a proxy they hold) has voted in the
 * app - kept apart from the vote itself, so a secret ballot stays secret
 * and nobody votes twice.
 */
class GeneralMeetingBallotParticipation extends Model
{
    protected $fillable = ['ballot_id', 'slot', 'voter_id'];

    public function ballot(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingBallot::class, 'ballot_id');
    }

    public function voter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voter_id');
    }
}
