<?php

namespace App\Http\Controllers\Api\GeneralMeeting;

use App\Http\Controllers\Controller;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingAgendaItem;
use App\Models\GeneralMeetingBallot;
use App\Services\GeneralMeetingVotingService;
use App\Services\MemberCardService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeneralMeetingShowController extends Controller
{
    /**
     * Show a general meeting with its agenda
     *
     * For active members. `agenda` is empty until the board publishes it.
     * Each item has its `type` (info, proposal, statute_amendment,
     * dissolution, election), a short-lived `document_url` to the proposal
     * if there is one, the `candidates` of an election, and `result` once
     * it's been voted on: the outcome (adopted, rejected, no_quorum,
     * elected, next_round, lot_needed), `elected` for an election, and a
     * `summary` line with the numbers, votes by mail included.
     * `advance_voting` says whether, and where, members can mail their
     * votes before the meeting (statutes art. 15.6).
     */
    #[Group('General meetings')]
    public function __invoke(Request $request, GeneralMeeting $generalMeeting, MemberCardService $passes, GeneralMeetingVotingService $voting): JsonResponse
    {
        $user = $request->user();
        abort_unless($passes->activeMembership($user) || $user->can('View:GeneralMeeting'), 403);

        $published = $generalMeeting->agenda_published_at !== null;
        $items = $published ? $generalMeeting->agendaItems()->with(['candidates', 'ballots'])->get() : collect();

        return response()->json(['data' => [
            'id' => $generalMeeting->id,
            'title' => $generalMeeting->title,
            'starts_at' => $generalMeeting->starts_at->toIso8601String(),
            'location' => $generalMeeting->location,
            'advance_voting' => $generalMeeting->advance_voting_open ? [
                'email' => $generalMeeting->advance_voting_email,
                'from' => $generalMeeting->advanceVotingOpensAt()->toIso8601String(),
                'until' => $generalMeeting->starts_at->toIso8601String(),
            ] : null,
            'minutes_url' => $generalMeeting->minutesUrl(),
            'agenda' => $items->values()->map(fn (GeneralMeetingAgendaItem $item, int $index) => [
                'number' => $index + 1,
                'title' => $item->title,
                'description' => $item->description,
                'type' => $item->type->value,
                'document_url' => $item->documentUrl('document_path'),
                'candidates' => $item->candidates->pluck('name')->all(),
                'result' => ($ballot = $item->ballots->whereNotNull('closed_at')->sortByDesc('round')->first())
                    ? self::result($voting, $ballot)
                    : null,
            ])->all(),
        ]]);
    }

    /**
     * @return array{outcome: string, elected: string|null, summary: string}
     */
    private static function result(GeneralMeetingVotingService $voting, GeneralMeetingBallot $ballot): array
    {
        return [
            'outcome' => $ballot->outcome->value,
            'elected' => $ballot->electedCandidate?->name,
            'summary' => $voting->summary($ballot),
        ];
    }
}
