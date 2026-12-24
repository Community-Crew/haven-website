<?php

namespace App\Http\Controllers\Api\GeneralMeeting;

use App\Http\Controllers\Controller;
use App\Models\GeneralMeeting;
use App\Services\GeneralMeetingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeneralMeetingScanController extends Controller
{
    /**
     * Scan a pass at a general meeting
     *
     * For the board (permission `Update:GeneralMeeting`). The first scan of
     * a member is arriving, the next leaving, a scan after that coming back.
     * `result` is arrived, left, already_arrived / already_left (scanned
     * again within a minute: nothing changed), not_member, suspended (no
     * access, statutes art. 15.1), or invalid /
     * expired for the pass itself. `capacity` is member, or appeal for a
     * suspended member let in for their appeal (art. 6.8, no vote).
     * `voted_in_advance` means they mailed their votes: those stand
     * (art. 15.6), so they don't vote again on the items in the mail,
     * listed by title in `advance_items`.
     * `tally` is who's in the room and how many votes there are now,
     * proxies and votes in advance included. `photo_url` is their
     * photo for the board (permission `ViewPhoto:User`).
     */
    #[Group('General meetings')]
    public function __invoke(Request $request, GeneralMeeting $generalMeeting, GeneralMeetingService $meetings): JsonResponse
    {
        abort_unless($request->user()->can('update', $generalMeeting), 403);

        $validated = $request->validate(['code' => ['required', 'string', 'max:64']]);

        return response()->json(['data' => $meetings->scan($generalMeeting, $validated['code'], $request->user())]);
    }
}
