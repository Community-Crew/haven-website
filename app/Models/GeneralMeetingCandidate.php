<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone up for election on an agenda item: a member with an account, or
 * just a name.
 */
class GeneralMeetingCandidate extends Model
{
    protected $fillable = ['agenda_item_id', 'user_id', 'name', 'position'];

    public function agendaItem(): BelongsTo
    {
        return $this->belongsTo(GeneralMeetingAgendaItem::class, 'agenda_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
