<?php

namespace App\Models;

use App\Enums\AgendaItemType;
use App\Traits\Auditable;
use App\Traits\HasStoredDocuments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One item on a general meeting's agenda, with an optional document (the
 * proposal, or the full text of a statute change, art. 19.2), its
 * candidates when it's an election, and its ballots.
 */
class GeneralMeetingAgendaItem extends Model
{
    use Auditable, HasStoredDocuments;

    /**
     * @var array<string, string>
     */
    protected array $storedDocuments = ['document_path' => 'document_name'];

    protected $fillable = [
        'general_meeting_id',
        'position',
        'title',
        'description',
        'type',
        'is_second_meeting',
        'document_path',
        'document_name',
    ];

    protected $casts = [
        'type' => AgendaItemType::class,
        'position' => 'integer',
        'is_second_meeting' => 'boolean',
    ];

    public function generalMeeting(): BelongsTo
    {
        return $this->belongsTo(GeneralMeeting::class);
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(GeneralMeetingCandidate::class, 'agenda_item_id')->orderBy('position')->orderBy('id');
    }

    public function ballots(): HasMany
    {
        return $this->hasMany(GeneralMeetingBallot::class, 'agenda_item_id')->orderBy('round');
    }

    public function advanceChoices(): HasMany
    {
        return $this->hasMany(GeneralMeetingAdvanceChoice::class, 'agenda_item_id');
    }

    public function openBallot(): ?GeneralMeetingBallot
    {
        return $this->ballots()->whereNull('closed_at')->first();
    }

    public function lastBallot(): ?GeneralMeetingBallot
    {
        return $this->ballots()->reorder()->latest('round')->first();
    }
}
