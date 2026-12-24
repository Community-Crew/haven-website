<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasStoredDocuments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A member's votes sent in advance by mail (statutes art. 15.6), as the
 * board received them. The votes themselves are in the mail; this records
 * that they count, and keeps the mail.
 */
class GeneralMeetingAdvanceVote extends Model
{
    use Auditable, HasStoredDocuments;

    /**
     * @var array<string, string>
     */
    protected array $storedDocuments = ['document_path' => 'document_name'];

    protected $fillable = [
        'general_meeting_id',
        'user_id',
        'received_at',
        'document_path',
        'document_name',
        'recorded_by',
    ];

    protected $casts = [
        'received_at' => 'datetime',
    ];

    public function generalMeeting(): BelongsTo
    {
        return $this->belongsTo(GeneralMeeting::class);
    }

    public function choices(): HasMany
    {
        return $this->hasMany(GeneralMeetingAdvanceChoice::class, 'advance_vote_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
