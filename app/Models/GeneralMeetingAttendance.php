<?php

namespace App\Models;

use App\Enums\AttendanceCapacity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stretch of someone being in the room at a general meeting: a member
 * (scanned or by hand), or someone else with access (see AttendanceCapacity).
 */
class GeneralMeetingAttendance extends Model
{
    protected $fillable = [
        'general_meeting_id',
        'user_id',
        'guest_name',
        'capacity',
        'is_remote',
        'arrived_at',
        'left_at',
        'member_number',
        'has_voting_rights',
        'recorded_by',
    ];

    protected $casts = [
        'capacity' => AttendanceCapacity::class,
        'is_remote' => 'boolean',
        'arrived_at' => 'datetime',
        'left_at' => 'datetime',
        'member_number' => 'integer',
        'has_voting_rights' => 'boolean',
    ];

    public function generalMeeting(): BelongsTo
    {
        return $this->belongsTo(GeneralMeeting::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function displayName(): string
    {
        return $this->user?->name ?? $this->guest_name ?? '?';
    }
}
