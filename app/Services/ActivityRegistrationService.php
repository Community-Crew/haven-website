<?php

namespace App\Services;

use App\Enums\RegistrationAudience;
use App\Enums\RegistrationStatus;
use App\Mail\ActivityWaitlistPromotedMail;
use App\Models\AgendaItem;
use App\Models\AgendaItemRegistration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Signing up for activities. A full activity has a waiting list: when a
 * spot frees up (someone cancels, or the board raises the limit) the first
 * in line moves up and gets a mail. Everything that counts spots runs with
 * the activity row locked, so two people can't take the last spot at once.
 */
class ActivityRegistrationService
{
    public const NOT_OPEN = 'REGISTRATION_CLOSED';

    public const NOT_ELIGIBLE = 'REGISTRATION_NOT_ELIGIBLE';

    public function __construct(private MemberCardService $passes) {}

    public function isEligible(User $user, AgendaItem $item): bool
    {
        if ($user->anonymized_at) {
            return false;
        }

        return match ($item->registration_audience ?? RegistrationAudience::RESIDENTS) {
            RegistrationAudience::RESIDENTS => $user->isCurrentResident(),
            RegistrationAudience::MEMBERS => $this->passes->activeMembership($user) !== null,
            RegistrationAudience::EVERYONE => true,
        };
    }

    /**
     * Why this user can't sign up right now, or null if they can.
     */
    public function refusal(User $user, AgendaItem $item): ?string
    {
        if (! $item->isRegistrationOpen()) {
            return self::NOT_OPEN;
        }

        return $this->isEligible($user, $item) ? null : self::NOT_ELIGIBLE;
    }

    public function registrationFor(User $user, AgendaItem $item): ?AgendaItemRegistration
    {
        return $item->registrations()->where('user_id', $user->id)->first();
    }

    /**
     * Signs up, or joins the waiting list when it's full. Signing up while
     * already signed up (or on the list) changes nothing.
     */
    public function register(User $user, AgendaItem $item): AgendaItemRegistration
    {
        return DB::transaction(function () use ($user, $item) {
            $item = AgendaItem::query()->lockForUpdate()->findOrFail($item->getKey());
            $registration = $this->registrationFor($user, $item);

            if ($registration && $registration->status !== RegistrationStatus::CANCELLED) {
                return $registration;
            }

            $spotsLeft = $item->spotsLeft();

            // A new row, not the cancelled one revived: the waiting list
            // goes by id, so this puts them at the back.
            $registration?->delete();

            return AgendaItemRegistration::create([
                'agenda_item_id' => $item->id,
                'user_id' => $user->id,
                'status' => $spotsLeft === null || $spotsLeft > 0 ? RegistrationStatus::REGISTERED : RegistrationStatus::WAITLISTED,
                'queued_at' => now(),
            ]);
        });
    }

    /**
     * Gives up a spot or a place on the waiting list. A freed spot goes to
     * the first in line.
     */
    public function cancel(AgendaItemRegistration $registration): void
    {
        $promoted = DB::transaction(function () use ($registration) {
            $item = AgendaItem::query()->withTrashed()->lockForUpdate()->findOrFail($registration->agenda_item_id);
            $registration->refresh();

            if ($registration->status === RegistrationStatus::CANCELLED) {
                return [];
            }

            $registration->update(['status' => RegistrationStatus::CANCELLED, 'cancelled_at' => now()]);

            return $this->fillFreeSpots($item);
        });

        $this->notifyPromoted($promoted);
    }

    /**
     * After the limit was raised or removed: move people up from the
     * waiting list into the new spots.
     */
    public function promoteFromWaitlist(AgendaItem $item): void
    {
        $promoted = DB::transaction(fn () => $this->fillFreeSpots(
            AgendaItem::query()->lockForUpdate()->findOrFail($item->getKey()),
        ));

        $this->notifyPromoted($promoted);
    }

    /**
     * Call with the item locked. Nobody moves up once the activity has
     * started: by then a spot is no use to them.
     *
     * @return list<AgendaItemRegistration>
     */
    private function fillFreeSpots(AgendaItem $item): array
    {
        if (! $item->registration_enabled || $item->trashed() || ! $item->startsAt()->isFuture()) {
            return [];
        }

        $spotsLeft = $item->spotsLeft();
        $waiting = $item->registrations()->waitlisted()->orderBy('id');

        if ($spotsLeft !== null) {
            $waiting->limit($spotsLeft);
        }

        return $waiting->get()
            ->each(fn (AgendaItemRegistration $registration) => $registration->update(['status' => RegistrationStatus::REGISTERED]))
            ->all();
    }

    /**
     * After the transaction, so a mail never goes out for a change that was
     * rolled back.
     *
     * @param  list<AgendaItemRegistration>  $promoted
     */
    private function notifyPromoted(array $promoted): void
    {
        foreach ($promoted as $registration) {
            Mail::to($registration->user)->send(new ActivityWaitlistPromotedMail($registration));
        }
    }

    /**
     * Checks someone in at the door with their Haven pass.
     *
     * @return array{result: 'checked_in'|'already_checked_in'|'waitlisted'|'not_registered'|'invalid'|'expired', name: string|null, kind: string|null, checked_in_at: string|null}
     */
    public function checkIn(AgendaItem $item, string $scanned): array
    {
        [$pass, $user] = $this->passes->resolve($scanned);

        if ($pass !== 'valid') {
            return $this->checkInResult($pass, $user);
        }

        $registration = $this->registrationFor($user, $item);

        $result = match (true) {
            $registration === null, $registration->status === RegistrationStatus::CANCELLED => 'not_registered',
            $registration->status === RegistrationStatus::WAITLISTED => 'waitlisted',
            $registration->checked_in_at !== null => 'already_checked_in',
            default => 'checked_in',
        };

        if ($result === 'checked_in') {
            $registration->update(['checked_in_at' => now()]);
        }

        return $this->checkInResult($result, $user, $registration);
    }

    /**
     * @return array{result: string, name: string|null, kind: string|null, checked_in_at: string|null}
     */
    private function checkInResult(string $result, ?User $user, ?AgendaItemRegistration $registration = null): array
    {
        return [
            'result' => $result,
            'name' => $user?->name,
            'kind' => $user ? $this->passes->kind($user) : null,
            'checked_in_at' => $registration?->checked_in_at?->toIso8601String(),
        ];
    }
}
