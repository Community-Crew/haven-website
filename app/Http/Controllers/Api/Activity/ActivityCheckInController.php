<?php

namespace App\Http\Controllers\Api\Activity;

use App\Http\Controllers\Controller;
use App\Models\AgendaItem;
use App\Services\ActivityRegistrationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityCheckInController extends Controller
{
    /**
     * Check someone in at an activity
     *
     * For people allowed to check passes (permission `View:CheckMemberCard`),
     * and for the activity's organiser and organising commission. Send the
     * scanned Haven pass. `result` is checked_in,
     * already_checked_in, waitlisted, not_registered, or invalid/expired for
     * the pass itself; `kind` is member or resident. `answers` holds their
     * answers to the sign-up questions (label and value), for the door.
     * `photo_url` is a short-lived link to their photo, only for the board
     * (permission `ViewPhoto:User`); null otherwise or without a photo.
     */
    #[Group('Activities')]
    public function __invoke(Request $request, AgendaItem $agendaItem, ActivityRegistrationService $registrations): JsonResponse
    {
        abort_unless($agendaItem->registration_enabled, 404);
        abort_unless($registrations->canCheckIn($request->user(), $agendaItem), 403);

        $validated = $request->validate(['code' => ['required', 'string', 'max:64']]);

        return response()->json(['data' => $registrations->checkIn($agendaItem, $validated['code'], $request->user())]);
    }
}
