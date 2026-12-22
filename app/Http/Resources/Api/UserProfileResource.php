<?php

namespace App\Http\Resources\Api;

use App\Models\AppSetting;
use App\Services\ActivityRegistrationService;
use App\Services\DiscordService;
use App\Services\MemberCardService;
use App\Services\PhoneVerificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * The unique internal identifier.
             *
             * @example 2
             */
            'id' => $this->id,
            /**
             * The name of the users.
             *
             * @example Jan Klaas
             */
            'name' => $this->name,
            /**
             * The email of the user.
             *
             * @example jan.klaas@voorbeeld.nl
             */
            'email' => $this->email,
            /**
             * The user's own phone number, in international format.
             *
             * @example +31612345678
             */
            'phone' => $this->phone,
            /**
             * Whether the phone number was verified over WhatsApp.
             */
            'phone_verified' => $this->phone_verified_at !== null && filled($this->phone),
            /**
             * Whether reserving needs a verified number. When true and
             * `phone_verified` is false, start a verification first.
             */
            'phone_verification_required' => AppSetting::phoneVerificationRequired(),
            /**
             * Whether verifying over WhatsApp is possible at all.
             */
            'phone_verification_available' => app(PhoneVerificationService::class)->enabled(),
            /**
             * Access to Haven's Discord server. `available`: linking is set
             * up at all; `eligible`: they're a resident or member, so
             * POST /user/discord works; `linked`/`username`: the Discord
             * account they linked.
             */
            'discord' => [
                'available' => ($discord = app(DiscordService::class))->enabled(),
                'eligible' => $discord->eligible($this->resource),
                'linked' => $this->discord_id !== null,
                /**
                 * @example janklaas
                 */
                'username' => $this->discord_username,
            ],
            /**
             * The user's own birth date.
             *
             * @example 1999-04-12
             */
            'birth_date' => $this->birth_date,
            /**
             * The open membership, or null for non-members.
             */
            'membership' => $this->currentMembership ? [
                'status' => $this->currentMembership->status->value,
                /**
                 * Given when the membership first becomes active.
                 *
                 * @example 42
                 */
                'member_number' => $this->currentMembership->member_number,
                'identity_verified' => $this->currentMembership->identity_verified_at !== null,
                'documents_accepted' => $this->currentMembership->documents_accepted_at !== null,
                'is_beneficiary' => (bool) $this->currentMembership->memberType?->is_beneficiary,
                'is_honorary' => (bool) $this->currentMembership->memberType?->is_honorary,
            ] : null,
            /**
             * Moved out: the profile is all they can still use.
             */
            'is_former_resident' => $this->resource->isFormerResident(),
            /**
             * Only kept for former residents, whose unit is gone.
             */
            'postal_address' => $this->postal_address,
            /**
             * When a former resident's data is removed, or null if it stays
             * because they're a beneficiary or honorary member.
             */
            'anonymizes_at' => $this->moved_out_at && ! $this->resource->hasRetainedMembership()
                ? $this->resource->anonymizesAt()->toIso8601String()
                : null,
            /**
             * The open sublet they're the resident or the subletter of, or
             * null. See POST /user/sublet.
             */
            'sublet' => ($sublet = $this->resource->openSubletOut() ?? $this->resource->subletIn)
                ? new SubletResource($sublet)
                : null,
            /**
             * Their unit is sublet right now, so reservations etc. are
             * blocked until this date (inclusive), or null.
             *
             * @example 2027-07-31
             */
            'paused_until' => $this->resource->pausingSublet()?->ends_on->toDateString(),
            'is_activated' => ! is_null($this->activated_at),
            'activated_at' => $this->activated_at ? $this->activated_at->toIso8601String() : null,
            'privacy_policy_accepted' => $this->resource->hasAcceptedCurrentPrivacyPolicy(),
            'privacy_policy_accepted_at' => $this->privacy_policy_accepted_at ? $this->privacy_policy_accepted_at->toIso8601String() : null,
            /**
             * The current user's app settings - same shape as GET /user/settings.
             */
            'settings' => new UserSettingsResource($this->resource),
            /**
             * The unit of the current user.
             */
            'unit' => $this->when($this->unit_id, function () {
                return [
                    /**
                     * The unique internal identifier of the unit of the current user.
                     *
                     * @example 2
                     */
                    'id' => $this->unit->id,
                    /**
                     * The building of the current user.
                     *
                     * @example Pollux
                     */
                    'building' => $this->unit->building,
                    /**
                     * The floor (or house number for terra) of the current user.
                     *
                     * @example 15
                     */
                    'floor' => $this->unit->floor,
                    /**
                     * The unit the current user is residing in.
                     *
                     * @example 01
                     */
                    'unit' => $this->unit->unit,
                    /**
                     * The optional subunit of the current user.
                     *
                     * @example E
                     */
                    'subunit' => $this->unit->subunit,
                ];
            }),
            /**
             * The roles the current user is part of.
             *
             * @example ["Resident"]
             */
            'roles' => $this->roles->pluck('name'),
            /**
             * May scan other members' cards (permission View:CheckMemberCard).
             */
            'can_check_member_cards' => $this->resource->can('View:CheckMemberCard'),
            /**
             * What their Haven pass says: member or resident (members win),
             * or null when they have none.
             */
            'pass_kind' => app(MemberCardService::class)->kind($this->resource),
            /**
             * Organises (or may check passes at) an activity with sign-ups
             * from today on, so the app offers the scanner for it.
             */
            'can_check_in_activities' => app(ActivityRegistrationService::class)->checkInActivities($this->resource)->isNotEmpty(),
        ];
    }
}
