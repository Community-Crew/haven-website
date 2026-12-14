<?php

namespace App\Services;

use App\Models\Sublet;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Starting a sublet: the resident creating it is their OK, and the code it
 * gets is how the subletter activates an account for the unit. Ending one
 * is ResidentOffboardingService::endSublet(), since that moves the
 * subletter out.
 */
class SubletService
{
    /**
     * $createdBy is the board member making it on the resident's behalf,
     * having got their OK; null when the resident makes it themselves.
     */
    public function create(User $resident, Carbon $startsOn, Carbon $endsOn, ?User $createdBy = null): Sublet
    {
        $reason = self::whyCannotSublet($resident);

        if ($reason) {
            throw ValidationException::withMessages(['sublet' => $reason]);
        }

        return Sublet::create([
            'unit_id' => $resident->unit_id,
            'resident_id' => $resident->id,
            'created_by_id' => $createdBy?->id,
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $endsOn->toDateString(),
        ]);
    }

    public static function whyCannotSublet(User $resident): ?string
    {
        return match (true) {
            $resident->activated_at === null || $resident->unit_id === null || $resident->isFormerResident() => 'Only residents can sublet their unit.',
            $resident->isSubletter() => 'A subletter can\'t sublet the unit on.',
            $resident->openSubletOut() !== null => 'There\'s already a sublet for this resident. End it before starting a new one.',
            default => null,
        };
    }

    /**
     * Links the subletter's account to the sublet and its unit. False when
     * someone else claimed the code first (two people trying it at once).
     */
    public function claim(Sublet $sublet, User $subletter, array $attributes = []): bool
    {
        return DB::transaction(function () use ($sublet, $subletter, $attributes) {
            $claimed = Sublet::query()
                ->claimable()
                ->whereKey($sublet->id)
                ->update(['subletter_id' => $subletter->id, 'claimed_at' => now(), 'updated_at' => now()]);

            if ($claimed === 0) {
                return false;
            }

            $subletter->update([
                ...$attributes,
                'unit_id' => $sublet->unit_id,
                'previous_unit_id' => null,
                'activated_at' => now(),
                'moved_out_at' => null,
                'postal_address' => null,
            ]);

            return true;
        });
    }
}
