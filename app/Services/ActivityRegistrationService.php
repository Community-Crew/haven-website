<?php

namespace App\Services;

use App\Enums\RegistrationAudience;
use App\Enums\RegistrationStatus;
use App\Mail\ActivityWaitlistPromotedMail;
use App\Models\AgendaItem;
use App\Models\AgendaItemRegistration;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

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

    /**
     * Board (may edit agenda items), the organiser or the organising
     * commission: may see who's coming and what they answered.
     */
    public function canManage(User $user, AgendaItem $item): bool
    {
        return $user->can('update', $item) || $item->isOrganisedBy($user);
    }

    /**
     * Anyone who may check passes at all, plus whoever runs this activity.
     */
    public function canCheckIn(User $user, AgendaItem $item): bool
    {
        return $user->can('View:CheckMemberCard') || $this->canManage($user, $item);
    }

    /**
     * Activities with sign-ups this user may check people in at, from this
     * morning on.
     *
     * @return Collection<int, AgendaItem>
     */
    public function checkInActivities(User $user): Collection
    {
        $all = $user->can('View:CheckMemberCard') || $user->can('Update:AgendaItem');
        $organisations = $all ? [] : $user->organisations()->pluck('organisations.id')->all();

        return AgendaItem::query()
            ->where('registration_enabled', true)
            ->where('end_date', '>=', now()->subHours(6))
            ->when(! $all, fn ($query) => $query->where(fn ($query) => $query
                ->where('user_id', $user->id)
                ->orWhereIn('organisation_id', $organisations)))
            ->orderBy('start_date')
            ->limit(30)
            ->get();
    }

    /**
     * Validation rules for the answers to an activity's questions, keyed by
     * question id.
     *
     * @return array<string, list<mixed>>
     */
    public function answerRules(AgendaItem $item): array
    {
        $rules = ['answers' => ['nullable', 'array']];

        foreach ($item->questions() as $question) {
            $key = 'answers.'.$question['id'];
            $required = $question['required'] ? 'required' : 'nullable';

            $rules[$key] = match ($question['type']) {
                'short' => [$required, 'string', 'max:255'],
                'long' => [$required, 'string', 'max:2000'],
                'choice' => [$required, 'string', Rule::in($question['options'])],
                // A required yes/no means "must tick it", like agreeing to something.
                'boolean' => $question['required'] ? ['required', 'accepted'] : ['nullable', 'boolean'],
            };
        }

        return $rules;
    }

    /**
     * Only answers to questions the activity actually asks, typed.
     *
     * @param  array<string, mixed>|null  $answers
     * @return array<string, string|bool>
     */
    public function cleanAnswers(AgendaItem $item, ?array $answers): array
    {
        $clean = [];

        foreach ($item->questions() as $question) {
            $value = $answers[$question['id']] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $clean[$question['id']] = $question['type'] === 'boolean'
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN)
                : trim((string) $value);
        }

        return $clean;
    }

    /**
     * Totals for choice and yes/no questions, over who's signed up (not the
     * waiting list) - "vega: 5" for the shopping list.
     *
     * @return list<array{id: string, label: string, counts: array<string, int>}>
     */
    public function answerSummary(AgendaItem $item): array
    {
        $answers = $item->registrations()->registered()->get()->pluck('answers');

        return collect($item->questions())
            ->filter(fn ($question) => in_array($question['type'], ['choice', 'boolean'], true))
            ->map(function ($question) use ($answers) {
                $values = $question['type'] === 'boolean' ? ['yes', 'no'] : $question['options'];
                $counts = array_fill_keys($values, 0);

                foreach ($answers as $given) {
                    $value = $given[$question['id']] ?? null;
                    $key = $question['type'] === 'boolean' ? ($value ? 'yes' : 'no') : $value;

                    if ($key !== null && array_key_exists($key, $counts)) {
                        $counts[$key]++;
                    }
                }

                return ['id' => $question['id'], 'label' => $question['label'], 'counts' => $counts];
            })
            ->values()
            ->all();
    }

    public function registrationFor(User $user, AgendaItem $item): ?AgendaItemRegistration
    {
        return $item->registrations()->where('user_id', $user->id)->first();
    }

    /**
     * Signs up, or joins the waiting list when it's full. Signing up while
     * already signed up (or on the list) changes nothing.
     */
    public function register(User $user, AgendaItem $item, array $answers = []): AgendaItemRegistration
    {
        return DB::transaction(function () use ($user, $item, $answers) {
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
                'answers' => $answers ?: null,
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
     * $viewer is whoever scans: `photo_url` is only filled in for the board.
     *
     * @return array{result: 'checked_in'|'already_checked_in'|'waitlisted'|'not_registered'|'invalid'|'expired', name: string|null, kind: string|null, is_resident: bool|null, photo_url: string|null, checked_in_at: string|null, answers: list<array{label: string, value: string|bool}>}
     */
    public function checkIn(AgendaItem $item, string $scanned, ?User $viewer = null): array
    {
        [$pass, $user] = $this->passes->resolve($scanned);

        if ($pass !== 'valid') {
            return $this->checkInResult($pass, $user, viewer: $viewer);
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

        return $this->checkInResult($result, $user, $registration, $item, $viewer);
    }

    /**
     * Only what the door needs: organisers see this without any right to
     * check passes in general.
     *
     * The answers to questions marked "show at check-in" come along, so the
     * door sees a diet or an allergy right away: whoever may check in here
     * may see them (board and organisers).
     *
     * @return array{result: string, name: string|null, kind: string|null, is_resident: bool|null, photo_url: string|null, checked_in_at: string|null, answers: list<array{label: string, value: string|bool}>}
     */
    private function checkInResult(string $result, ?User $user, ?AgendaItemRegistration $registration = null, ?AgendaItem $item = null, ?User $viewer = null): array
    {
        $given = $registration?->answers ?? [];
        $answers = $item && $registration && $registration->status !== RegistrationStatus::CANCELLED
            ? collect($item->questions())
                ->filter(fn ($question) => $question['show_at_check_in'] && array_key_exists($question['id'], $given))
                ->map(fn ($question) => ['label' => $question['label'], 'value' => $given[$question['id']]])
                ->values()
                ->all()
            : [];

        return [
            'result' => $result,
            'name' => $user?->name,
            'kind' => $user ? $this->passes->kind($user) : null,
            'is_resident' => $user?->isCurrentResident(),
            'photo_url' => $user?->photoUrlFor($viewer),
            'checked_in_at' => $registration?->checked_in_at?->toIso8601String(),
            'answers' => $answers,
        ];
    }
}
