<?php

namespace App\Models;

use App\Enums\SubletEndReason;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A resident subletting their unit for a period (Vestide allows this).
 *
 * The resident creates it in the app - that's their OK - or the board does
 * after getting that OK (created_by). Either way the one-time code goes to
 * the subletter, who activates their account with it like with a normal
 * registration code. From starts_on until it ends, the subletter uses the
 * app for the unit and the resident's own access is paused. It ends on its
 * own after ends_on (app:end-expired-sublets), or earlier by the resident or
 * the board; the subletter is then moved out like any former resident.
 */
class Sublet extends Model
{
    use Auditable;

    public const CODE_PREFIX = 'SUB';

    protected $fillable = [
        'unit_id',
        'resident_id',
        'subletter_id',
        'created_by_id',
        'starts_on',
        'ends_on',
        'claimed_at',
        'ended_at',
        'end_reason',
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'claimed_at' => 'datetime',
        'ended_at' => 'datetime',
        'end_reason' => SubletEndReason::class,
    ];

    protected static function booted(): void
    {
        static::creating(function (Sublet $sublet) {
            // random_bytes rather than fake(): faker is require-dev only.
            $sublet->code ??= sprintf(
                '%s-%s-%s',
                self::CODE_PREFIX,
                strtoupper(bin2hex(random_bytes(2))),
                strtoupper(bin2hex(random_bytes(2))),
            );
        });
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function resident(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resident_id');
    }

    public function subletter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subletter_id');
    }

    /**
     * The board member who created it for the resident; null if the
     * resident made it themselves.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }

    /**
     * Claimed by a subletter and started: the resident's access is paused.
     */
    public function scopeRunning(Builder $query): Builder
    {
        return $query->open()
            ->whereNotNull('subletter_id')
            ->whereDate('starts_on', '<=', today());
    }

    /**
     * Past its last day and not ended yet.
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->open()->whereDate('ends_on', '<', today());
    }

    /**
     * A code the subletter can still activate with.
     */
    public function scopeClaimable(Builder $query): Builder
    {
        return $query->open()
            ->whereNull('subletter_id')
            ->whereDate('ends_on', '>=', today());
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    public function hasStarted(): bool
    {
        return $this->starts_on->lte(today());
    }

    public function status(): string
    {
        return match (true) {
            ! $this->isOpen() => 'Ended',
            $this->subletter_id === null => 'Waiting for subletter',
            ! $this->hasStarted() => 'Starts '.$this->starts_on->format('d/m/Y'),
            default => 'Running',
        };
    }
}
