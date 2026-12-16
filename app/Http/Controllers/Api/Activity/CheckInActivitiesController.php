<?php

namespace App\Http\Controllers\Api\Activity;

use App\Http\Controllers\Controller;
use App\Models\AgendaItem;
use App\Services\ActivityRegistrationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckInActivitiesController extends Controller
{
    /**
     * Activities you can check people in at
     *
     * With sign-ups, from this morning on: all of them for people who may
     * check passes, otherwise the ones you organise (yourself or with your
     * commission).
     */
    #[Group('Activities')]
    public function __invoke(Request $request, ActivityRegistrationService $registrations): JsonResponse
    {
        return response()->json(['data' => $registrations->checkInActivities($request->user())
            ->map(fn (AgendaItem $item) => [
                'id' => $item->id,
                'title' => $item->title,
                'start_date' => $item->start_date,
                'end_date' => $item->end_date,
            ])
            ->values()]);
    }
}
