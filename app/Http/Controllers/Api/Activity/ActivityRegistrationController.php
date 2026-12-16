<?php

namespace App\Http\Controllers\Api\Activity;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\AgendaItem;
use App\Models\User;
use App\Services\ActivityRegistrationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityRegistrationController extends Controller
{
    public function __construct(private ActivityRegistrationService $registrations) {}

    /**
     * Your registration for an activity
     *
     * `status` is registered, waitlisted or null. `refusal` says why you
     * can't sign up: REGISTRATION_CLOSED (not open, past the deadline or
     * started) or REGISTRATION_NOT_ELIGIBLE (the activity is for residents
     * or members only).
     */
    #[Group('Activities')]
    public function show(Request $request, AgendaItem $agendaItem): JsonResponse
    {
        abort_unless($agendaItem->registration_enabled, 404);

        return response()->json(['data' => $this->state($request->user(), $agendaItem)]);
    }

    /**
     * Sign up for an activity
     *
     * Joins the waiting list when it's full. Signing up again changes nothing.
     * `answers` holds the answers to the activity's `registration.questions`,
     * keyed by question id: text for short/long/choice, true/false for
     * boolean.
     */
    #[Group('Activities')]
    public function store(Request $request, AgendaItem $agendaItem): JsonResponse
    {
        abort_unless($agendaItem->registration_enabled, 404);
        $user = $request->user();

        $existing = $this->registrations->registrationFor($user, $agendaItem);

        if ((! $existing || $existing->status === RegistrationStatus::CANCELLED)
            && ($refusal = $this->registrations->refusal($user, $agendaItem))) {
            return response()->json([
                'errors' => $refusal,
                'message' => $refusal === ActivityRegistrationService::NOT_OPEN
                    ? 'Registration for this activity is closed.'
                    : 'This activity is not open to you.',
            ], 422);
        }

        $validated = $request->validate($this->registrations->answerRules($agendaItem));
        $this->registrations->register($user, $agendaItem, $this->registrations->cleanAnswers($agendaItem, $validated['answers'] ?? null));

        return response()->json(['data' => $this->state($user, $agendaItem->fresh())]);
    }

    /**
     * Change your answers
     *
     * Until the activity starts, without losing your spot.
     */
    #[Group('Activities')]
    public function update(Request $request, AgendaItem $agendaItem): JsonResponse
    {
        abort_unless($agendaItem->registration_enabled, 404);
        $registration = $this->registrations->registrationFor($request->user(), $agendaItem);

        if (! $registration || $registration->status === RegistrationStatus::CANCELLED) {
            return response()->json(['errors' => 'NOT_REGISTERED', 'message' => 'You are not signed up for this activity.'], 422);
        }

        if (! $agendaItem->startsAt()->isFuture()) {
            return response()->json(['errors' => 'ACTIVITY_STARTED', 'message' => 'This activity has already started.'], 422);
        }

        $validated = $request->validate($this->registrations->answerRules($agendaItem));
        $registration->update(['answers' => $this->registrations->cleanAnswers($agendaItem, $validated['answers'] ?? null) ?: null]);

        return response()->json(['data' => $this->state($request->user(), $agendaItem)]);
    }

    /**
     * Cancel your registration
     *
     * Also leaves the waiting list. Possible until the activity starts; a
     * freed spot goes to the first on the waiting list.
     */
    #[Group('Activities')]
    public function destroy(Request $request, AgendaItem $agendaItem): JsonResponse
    {
        abort_unless($agendaItem->registration_enabled, 404);
        $user = $request->user();

        if (! $agendaItem->startsAt()->isFuture()) {
            return response()->json(['errors' => 'ACTIVITY_STARTED', 'message' => 'This activity has already started.'], 422);
        }

        if ($registration = $this->registrations->registrationFor($user, $agendaItem)) {
            $this->registrations->cancel($registration);
        }

        return response()->json(['data' => $this->state($user, $agendaItem->fresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(User $user, AgendaItem $item): array
    {
        $registration = $this->registrations->registrationFor($user, $item);
        $active = $registration && $registration->status !== RegistrationStatus::CANCELLED;

        return [
            'status' => $active ? $registration->status->value : null,
            /** 1 for first in line. */
            'waitlist_position' => $active ? $registration->waitlistPosition() : null,
            'checked_in' => $active && $registration->checked_in_at !== null,
            'can_cancel' => $active && $item->startsAt()->isFuture(),
            'refusal' => $active ? null : $this->registrations->refusal($user, $item),
            'spots_left' => $item->spotsLeft(),
            /** Your own answers, keyed by question id. */
            'answers' => $active ? (object) ($registration->answers ?? []) : null,
            /** Organiser, commission or board: may see the participant list. */
            'can_manage' => $this->registrations->canManage($user, $item),
        ];
    }
}
