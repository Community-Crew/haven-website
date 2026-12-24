<?php

namespace App\Http\Controllers\Api\GeneralMeeting;

use App\Http\Controllers\Controller;
use App\Models\GeneralMeeting;
use App\Services\GeneralMeetingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class GeneralMeetingRemoteAttendanceController extends Controller
{
    /**
     * Take part in a general meeting online
     *
     * Only when the board opened voting in the app for the meeting (statutes
     * art. 15.5), from an hour before the start. You're on the attendance
     * list as online from now, and can vote in the app on the items the
     * chair opens; follow the meeting on `electronic_voting.stream_url`.
     * Scanning your pass at the door later moves you into the room.
     * 422 with a `message` if you can't.
     */
    #[Group('General meetings')]
    public function store(Request $request, GeneralMeeting $generalMeeting, GeneralMeetingService $meetings): JsonResponse
    {
        try {
            $attendance = $meetings->joinRemotely($generalMeeting, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => [
            'remote' => $attendance->is_remote,
            'arrived_at' => $attendance->arrived_at->toIso8601String(),
        ]]);
    }

    /**
     * Stop taking part online
     *
     * You're off the attendance list from now; your votes cast so far stand.
     */
    #[Group('General meetings')]
    public function destroy(Request $request, GeneralMeeting $generalMeeting, GeneralMeetingService $meetings): JsonResponse
    {
        return response()->json(['data' => ['left' => $meetings->leaveRemotely($generalMeeting, $request->user())]]);
    }
}
