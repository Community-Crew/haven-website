<?php

namespace App\Http\Controllers\Api\Activity;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\AgendaItem;
use App\Models\AgendaItemRegistration;
use App\Services\ActivityRegistrationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityParticipantsController extends Controller
{
    /**
     * Who's coming
     *
     * For the board, the organiser and the organising commission: everyone
     * signed up or waiting, with their answers, plus totals per choice and
     * yes/no question over who's signed up.
     */
    #[Group('Activities')]
    public function __invoke(Request $request, AgendaItem $agendaItem, ActivityRegistrationService $registrations): JsonResponse
    {
        abort_unless($agendaItem->registration_enabled, 404);
        abort_unless($registrations->canManage($request->user(), $agendaItem), 403);

        $participants = $agendaItem->registrations()
            ->whereIn('status', [RegistrationStatus::REGISTERED, RegistrationStatus::WAITLISTED])
            ->with('user')
            ->orderByRaw("case status when 'registered' then 0 else 1 end")
            ->orderBy('id')
            ->get();

        $position = 0;

        return response()->json(['data' => [
            'questions' => $agendaItem->questions(),
            'summary' => $registrations->answerSummary($agendaItem),
            'participants' => $participants->map(fn (AgendaItemRegistration $registration) => [
                'name' => $registration->user->name,
                'status' => $registration->status->value,
                'waitlist_position' => $registration->status === RegistrationStatus::WAITLISTED ? ++$position : null,
                'signed_up_at' => $registration->queued_at,
                'checked_in_at' => $registration->checked_in_at,
                'answers' => (object) ($registration->answers ?? []),
            ]),
        ]]);
    }
}
