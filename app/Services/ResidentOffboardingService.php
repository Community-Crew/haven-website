<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Enums\SubletEndReason;
use App\Mail\ResidentMovedOutMail;
use App\Models\Media;
use App\Models\Membership;
use App\Models\RegistrationCode;
use App\Models\Reservation;
use App\Models\ReservationCheck;
use App\Models\ReservationNote;
use App\Models\SentEmail;
use App\Models\Sublet;
use App\Models\Unit;
use App\Models\User;
use App\Services\Keycloak\KeycloakAdminService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;

/**
 * A resident's way out: markMovedOut() (from a Vestide import or an admin)
 * detaches them from their unit and starts a RETENTION_DAYS grace period;
 * once that's over, app:anonymize-former-residents calls anonymize() to wipe
 * their personal data. In between they're a "former resident" - the only
 * mail they still get is the move-out notice (see GuardOutgoingMail).
 *
 * Anonymize rather than delete: reservations stay (minus anything personal)
 * so occupancy statistics remain correct, but nothing left can identify the
 * person.
 */
class ResidentOffboardingService
{
    /**
     * Long enough to sort out a dispute about a last reservation/check-out,
     * or a mistaken Vestide match, before the data is gone for good.
     */
    public const RETENTION_DAYS = 30;

    public function __construct(protected KeycloakAdminService $keycloak) {}

    /**
     * No-op for someone already moved out or anonymized. Returns whether
     * anything changed, so callers only notify people who were actually
     * moved out just now.
     */
    public function markMovedOut(User $user): bool
    {
        // Callers may hold a stale copy: a unit handover loads everyone on
        // the unit up front, and moving the resident out moves their
        // subletter out too - they mustn't be moved out (and mailed) twice.
        $user->refresh();

        if ($user->isFormerResident()) {
            return false;
        }

        DB::transaction(function () use ($user) {
            // Mark first: ending a membership below fires
            // MembershipStatusChangedMail via MembershipObserver, which the
            // mail guard then drops because they're a former resident.
            $user->update([
                'moved_out_at' => now(),
                // Kept so an undo can put them back where they lived.
                'previous_unit_id' => $user->unit_id,
                'unit_id' => null,
                'activated_at' => null,
                // The tag or key goes back with the home.
                'access_tag_hash' => null,
            ]);

            // Ending through the model (not a bulk update) so
            // MembershipObserver also ends their board positions.
            // An honorary membership isn't tied to living here, so it stays.
            $user->memberships()
                ->whereIn('status', MembershipStatus::open())
                ->whereDoesntHave('memberType', fn ($type) => $type->where('is_honorary', true))
                ->get()
                ->each(fn (Membership $membership) => $membership->update(['status' => MembershipStatus::ENDED]));

            // Without the resident's tenancy there's nothing left to sublet.
            $user->subletsOut()->open()->get()
                ->each(fn (Sublet $sublet) => $this->endSublet($sublet, SubletEndReason::RESIDENT_MOVED_OUT));

            // A subletter leaving ends their sublet, so the resident's
            // paused access comes back.
            if ($sublet = $user->subletIn()->first()) {
                $this->endSublet($sublet, SubletEndReason::SUBLETTER_LEFT);
            }
        });

        return true;
    }

    /**
     * Ends a sublet (or cancels an unclaimed one). The subletter is moved
     * out like any resident - access gone, one move-out notice, data
     * anonymized after RETENTION_DAYS - and the resident's paused access
     * comes back by itself. Returns whether anything changed.
     */
    public function endSublet(Sublet $sublet, SubletEndReason $reason): bool
    {
        if (! $sublet->isOpen()) {
            return false;
        }

        $subletter = DB::transaction(function () use ($sublet, $reason) {
            $sublet->update(['ended_at' => now(), 'end_reason' => $reason]);

            $subletter = $sublet->subletter;

            return $subletter && $this->markMovedOut($subletter) ? $subletter : null;
        });

        if ($subletter) {
            // Can run inside a caller's transaction (a unit handover): only
            // tell them once it has really happened.
            DB::afterCommit(fn () => $this->sendMovedOutNotice($subletter));
        }

        return true;
    }

    /**
     * A unit changing hands: move out whoever lives there now and issue a
     * fresh registration code for the next tenant. Used by the Vestide
     * mutaties import and by Vestide issuing a code for a single unit, so
     * both offboard people the same way.
     *
     * One transaction, so a failure issuing the code can't leave a unit's
     * outgoing resident unassigned with no replacement code. The move-out
     * notices only go out once it's committed - a rolled-back handover
     * mustn't have told anyone they're moving out.
     *
     * @return array{code: RegistrationCode, moved_out: array<int, User>}
     */
    public function handOverUnit(Unit $unit): array
    {
        $movedOut = [];

        $code = DB::transaction(function () use ($unit, &$movedOut) {
            foreach ($unit->users()->get() as $resident) {
                if ($this->markMovedOut($resident)) {
                    $movedOut[] = $resident;
                }
            }

            return $unit->registrationCodes()->create([]);
        });

        foreach ($movedOut as $resident) {
            $this->sendMovedOutNotice($resident);
        }

        return ['code' => $code, 'moved_out' => $movedOut];
    }

    public function sendMovedOutNotice(User $user, bool $requestedByUser = false): void
    {
        // It announces their data's removal, which doesn't apply to them.
        if ($user->hasRetainedMembership()) {
            return;
        }

        Mail::to($user)->send(new ResidentMovedOutMail($user, $requestedByUser));
    }

    /**
     * Someone deleting their own account from the app. Same path as moving
     * out - access gone now, data anonymized after RETENTION_DAYS, which the
     * board can still undo - but every open membership ends too, including
     * the beneficiary/honorary ones that would otherwise keep their data.
     */
    public function deleteAccountOnRequest(User $user): void
    {
        // Already anonymized, or already waiting for it with nothing left
        // keeping their data: asking again changes nothing (and mails nobody).
        if ($user->anonymized_at
            || ($user->isFormerResident() && ! $user->memberships()->whereIn('status', MembershipStatus::open())->exists())) {
            return;
        }

        DB::transaction(function () use ($user) {
            // Ended first and silently: the deletion mail below is the only
            // one they get. Through the model, so MembershipObserver still
            // ends board positions and updates a wallet pass.
            $user->memberships()
                ->whereIn('status', MembershipStatus::open())
                ->get()
                ->each(function (Membership $membership) {
                    $membership->notifiesMember = false;
                    $membership->update([
                        'status' => MembershipStatus::ENDED,
                        'ended_at' => $membership->ended_at ?? now()->toDateString(),
                    ]);
                });

            $this->markMovedOut($user);
        });

        $this->sendMovedOutNotice($user->refresh(), requestedByUser: true);
    }

    /**
     * Only possible before anonymization. Puts them back in the unit they
     * lived in, but doesn't re-activate them - that's still a registration
     * code or an admin's "Activate Now", same as anyone else.
     */
    public function undoMoveOut(User $user): void
    {
        if ($user->anonymized_at) {
            return;
        }

        $user->update([
            'moved_out_at' => null,
            'postal_address' => null,
            'unit_id' => $user->unit_id ?? $user->previous_unit_id,
            'previous_unit_id' => null,
        ]);
        $user->endBeneficiaryMemberships();
    }

    /**
     * Irreversible. The Keycloak account goes first: if that fails nothing
     * local has been touched yet, and the daily run simply retries.
     */
    public function anonymize(User $user): void
    {
        if ($user->anonymized_at) {
            return;
        }

        if ($user->keycloak_id) {
            $this->keycloak->deleteUser($user->keycloak_id);
        }

        // Best-effort: the hourly sync has normally taken their roles
        // already, but once discord_id is wiped it can't anymore.
        app(DiscordService::class)->removeRoles($user->discord_id);

        // Every model here is Auditable - logging stays off throughout, or
        // the anonymizing update itself would write the old name/email
        // straight back into activity_log.
        activity()->disableLogging();

        try {
            DB::transaction(fn () => $this->wipe($user));
        } finally {
            activity()->enableLogging();
        }
    }

    protected function wipe(User $user): void
    {
        $reservationIds = $user->reservations()->pluck('id');
        $checkIds = ReservationCheck::whereIn('reservation_id', $reservationIds)->pluck('id');
        $noteIds = ReservationNote::whereIn('reservation_id', $reservationIds)->pluck('id');
        $userMorph = $user->getMorphClass();

        // Check-in/out photos show the room as they left it, possibly with
        // them or their belongings in shot.
        Media::query()
            ->whereHas('links', fn ($query) => $query
                ->where('mediable_type', (new ReservationCheck)->getMorphClass())
                ->whereIn('mediable_id', $checkIds))
            ->get()
            ->each(function (Media $media) {
                $media->deleteFromDisk();
                $media->delete();
            });

        $user->setPhoto(null);

        // Admin notes are written about the resident.
        ReservationNote::whereKey($noteIds)->delete();

        // A reservation's title is free text the resident typed in.
        Reservation::whereKey($reservationIds)->update(['name' => null, 'share_user' => false]);

        SentEmail::query()
            ->where('user_id', $user->id)
            ->orWhere('to', $user->email)
            ->delete();

        Activity::query()
            ->where(fn ($query) => $query->where('causer_type', $userMorph)->where('causer_id', $user->id))
            ->orWhere(fn ($query) => $query->where('subject_type', $userMorph)->where('subject_id', $user->id))
            ->orWhere(fn ($query) => $query->where('subject_type', (new Reservation)->getMorphClass())->whereIn('subject_id', $reservationIds))
            ->orWhere(fn ($query) => $query->where('subject_type', (new ReservationCheck)->getMorphClass())->whereIn('subject_id', $checkIds))
            ->orWhere(fn ($query) => $query->where('subject_type', (new ReservationNote)->getMorphClass())->whereIn('subject_id', $noteIds))
            ->delete();

        // An erasure request can come from a beneficiary, whose membership
        // is still open. Bulk update: nothing should be mailed to them now.
        $user->memberships()
            ->whereIn('status', MembershipStatus::open())
            ->update(['status' => MembershipStatus::ENDED, 'ended_at' => now()->toDateString()]);

        $user->groups()->detach();
        $user->organisations()->detach();
        $user->roles()->detach();

        $user->forceFill([
            'name' => "Former resident #{$user->id}",
            'email' => "former-resident-{$user->id}@anonymized.invalid",
            // NOT NULL + unique, so a placeholder rather than null - the
            // real Keycloak account is gone, so nothing can log in as it.
            'keycloak_id' => "anonymized-{$user->id}",
            'keycloak_token' => null,
            'keycloak_refresh_token' => null,
            'remember_token' => null,
            'phone' => null,
            'discord_id' => null,
            'discord_username' => null,
            'discord_linked_at' => null,
            'birth_date' => null,
            'postal_address' => null,
            'access_tag_hash' => null,
            'pass_secret' => null,
            'calendar_token' => null,
            'calendar_token_hash' => null,
            'unit_id' => null,
            'previous_unit_id' => null,
            'activated_at' => null,
            'privacy_policy_accepted_at' => null,
            'moved_out_at' => $user->moved_out_at ?? now(),
            'anonymized_at' => now(),
        ])->save();
    }
}
