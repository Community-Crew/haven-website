<?php

namespace App\Http\Controllers\Api\GeneralMeeting;

use App\Http\Controllers\Controller;
use App\Models\GeneralMeetingBallot;
use App\Services\GeneralMeetingVotingService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class GeneralMeetingVoteController extends Controller
{
    /**
     * Vote in the app at a general meeting
     *
     * On a ballot from `open_ballots` of the meeting (statutes art. 15.5),
     * while you're at the meeting - in the room or online. `slot` is one of
     * the ballot's `slots`: your own vote, or one for a member who gave you a
     * proxy; `choice` one of its `options`. One vote per slot, final. In a
     * secret ballot the vote isn't stored with your name. 422 with a
     * `message` if it can't be cast.
     */
    #[Group('General meetings')]
    public function __invoke(Request $request, GeneralMeetingBallot $ballot, GeneralMeetingVotingService $voting): JsonResponse
    {
        $validated = $request->validate([
            'slot' => ['required', 'string', 'max:40'],
            'choice' => ['required', 'string', 'max:40'],
        ]);

        try {
            $voting->cast($ballot, $request->user(), $validated['slot'], $validated['choice']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['slots' => $voting->slotsFor($ballot, $request->user())]]);
    }
}
