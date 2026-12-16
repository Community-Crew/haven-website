<?php

namespace App\Http\Controllers\Api\Activity;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\AgendaItemRegistration;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyActivityRegistrationsController extends Controller
{
    /**
     * Your upcoming activities
     *
     * Activities you're signed up for or waiting for, soonest first.
     */
    #[Group('Activities')]
    public function __invoke(Request $request): JsonResponse
    {
        $registrations = AgendaItemRegistration::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('status', [RegistrationStatus::REGISTERED, RegistrationStatus::WAITLISTED])
            ->whereHas('agendaItem', fn ($query) => $query->whereNull('deleted_at')->where('end_date', '>=', now()))
            ->with('agendaItem.agenda')
            ->get()
            ->sortBy(fn (AgendaItemRegistration $registration) => $registration->agendaItem->start_date)
            ->values();

        return response()->json(['data' => $registrations->map(fn (AgendaItemRegistration $registration) => [
            'status' => $registration->status->value,
            'waitlist_position' => $registration->waitlistPosition(),
            'checked_in' => $registration->checked_in_at !== null,
            'activity' => [
                'id' => $registration->agendaItem->id,
                'title' => $registration->agendaItem->title,
                'agenda_slug' => $registration->agendaItem->agenda?->slug,
                'start_date' => $registration->agendaItem->start_date,
                'end_date' => $registration->agendaItem->end_date,
            ],
        ])]);
    }
}
