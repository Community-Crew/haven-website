<?php

namespace App\Models;

use App\Enums\RegistrationStatus;
use App\Traits\Auditable;
use App\Traits\ToleratesUnreadableEncryption;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone signed up for an activity (an agenda item with registration on),
 * or on its waiting list. One row per person per activity; signing up
 * again after cancelling replaces it, so the waiting list can simply go by
 * id.
 */
class AgendaItemRegistration extends Model
{
    use Auditable, ToleratesUnreadableEncryption;

    protected $fillable = [
        'agenda_item_id',
        'user_id',
        'status',
        'queued_at',
        'checked_in_at',
        'cancelled_at',
        'answers',
    ];

    protected $casts = [
        'status' => RegistrationStatus::class,
        'queued_at' => 'datetime',
        'checked_in_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'answers' => 'encrypted:array',
    ];

    protected $hidden = ['answers'];

    /**
     * Answers can be health data (a diet, an allergy): not in the audit log.
     */
    protected function auditExcept(): array
    {
        return ['updated_at', 'answers'];
    }

    public function agendaItem(): BelongsTo
    {
        return $this->belongsTo(AgendaItem::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeRegistered(Builder $query): Builder
    {
        return $query->where('status', RegistrationStatus::REGISTERED);
    }

    public function scopeWaitlisted(Builder $query): Builder
    {
        return $query->where('status', RegistrationStatus::WAITLISTED);
    }

    /**
     * 1 for first in line, null when not on the waiting list.
     */
    public function waitlistPosition(): ?int
    {
        if ($this->status !== RegistrationStatus::WAITLISTED) {
            return null;
        }

        return static::query()
            ->where('agenda_item_id', $this->agenda_item_id)
            ->waitlisted()
            ->where('id', '<', $this->id)
            ->count() + 1;
    }
}
