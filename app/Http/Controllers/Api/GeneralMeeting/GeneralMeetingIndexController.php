<?php

namespace App\Http\Controllers\Api\GeneralMeeting;

use App\Http\Controllers\Controller;
use App\Models\GeneralMeeting;
use App\Services\MemberCardService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeneralMeetingIndexController extends Controller
{
    /**
     * List general meetings
     *
     * For active members: every general meeting (ALV), newest first.
     * `minutes_url` is a short-lived download link to the minutes (PDF), or
     * null while there are none; fetch the list again for a fresh link.
     * `attended` says whether you were checked in at it. `has_agenda` says
     * the board published the agenda: fetch it from the meeting itself.
     */
    #[Group('General meetings')]
    public function __invoke(Request $request, MemberCardService $passes): JsonResponse
    {
        $user = $request->user();
        abort_unless($passes->activeMembership($user) || $user->can('ViewAny:GeneralMeeting'), 403);

        $meetings = GeneralMeeting::query()
            ->withExists(['attendances as attended' => fn ($query) => $query->where('user_id', $user->id)])
            ->orderByDesc('starts_at')
            ->limit(50)
            ->get();

        return response()->json(['data' => $meetings->map(fn (GeneralMeeting $meeting) => [
            'id' => $meeting->id,
            'title' => $meeting->title,
            'starts_at' => $meeting->starts_at->toIso8601String(),
            'location' => $meeting->location,
            'attended' => (bool) $meeting->attended,
            'has_agenda' => $meeting->agenda_published_at !== null,
            'has_minutes' => $meeting->minutes_path !== null,
            'minutes_url' => $meeting->minutesUrl(),
        ])->all()]);
    }
}
