<?php

namespace App\Http\Resources\Api;

use App\Models\Sublet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Sublet
 */
class SubletResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isResident = $request->user()?->id === $this->resident_id;

        return [
            'id' => $this->id,
            /**
             * Whether the current user is the resident who sublets, or the subletter.
             *
             * @example resident
             */
            'role' => $isResident ? 'resident' : 'subletter',
            /**
             * One-time code for the subletter to activate their account
             * with. Only shown to the resident, and only until it's used.
             *
             * @example SUB-3F9A-0C21
             */
            'code' => $this->when($isResident && $this->subletter_id === null, $this->code),
            /**
             * @example 2027-02-01
             */
            'starts_on' => $this->starts_on->toDateString(),
            /**
             * Last day, inclusive.
             *
             * @example 2027-07-31
             */
            'ends_on' => $this->ends_on->toDateString(),
            /**
             * Whether the subletter has activated their account.
             */
            'claimed' => $this->subletter_id !== null,
            /**
             * The subletter's name, for the resident.
             *
             * @example Sam de Vries
             */
            'subletter_name' => $this->when($isResident, fn () => $this->subletter?->name),
            /**
             * The resident's own access is paused while this is true.
             */
            'running' => $this->isOpen() && $this->subletter_id !== null && $this->hasStarted(),
        ];
    }
}
