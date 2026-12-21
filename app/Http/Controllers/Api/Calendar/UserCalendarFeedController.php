<?php

namespace App\Http\Controllers\Api\Calendar;

use App\Http\Controllers\Controller;
use App\Services\Calendar\CalendarFeedService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserCalendarFeedController extends Controller
{
    /**
     * Get my calendar link
     *
     * The personal link to subscribe to the Haven agenda in a calendar app
     * (Google, Apple, Outlook), made on first request. Anyone with the link
     * sees the agenda and your sign-ups, so it can be reset.
     */
    #[Group('Calendar')]
    public function show(Request $request, CalendarFeedService $feeds): JsonResponse
    {
        return $this->link($request, $feeds);
    }

    /**
     * Reset my calendar link
     *
     * A new link; the old one stops working (calendars subscribed to it
     * stop updating).
     */
    #[Group('Calendar')]
    public function reset(Request $request, CalendarFeedService $feeds): JsonResponse
    {
        $feeds->reset($request->user());

        return $this->link($request, $feeds);
    }

    private function link(Request $request, CalendarFeedService $feeds): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'url' => $feeds->url($user),
            'webcal_url' => $feeds->webcalUrl($user),
        ]]);
    }
}
