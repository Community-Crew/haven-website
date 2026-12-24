<?php

namespace App\Services;

use App\Enums\AgendaItemType;
use App\Enums\BallotMethod;
use App\Enums\BallotOutcome;
use App\Enums\VoteChoice;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingAgendaItem;
use App\Models\GeneralMeetingBallot;
use App\Models\GeneralMeetingBallotVote;
use App\Models\GeneralMeetingCandidate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Votes on a general meeting's agenda, by the statutes:
 *
 * - a decision needs an absolute majority of the votes cast (17.3); blank
 *   and invalid votes don't count as cast (17.4); a tie rejects (17.6);
 * - a statute change or dissolution needs two thirds of the votes cast,
 *   with two thirds of the members present or represented - except at the
 *   second meeting on it (19.3, 20.1);
 * - an election needs an absolute majority; without one there's a second
 *   vote, then revotes that each drop the candidate with the fewest votes
 *   (lot decides between equals), until someone has the majority or two
 *   tie, when lot decides who's elected (17.5);
 * - votes sent in advance by mail count as cast at the meeting, also in
 *   a revote (15.6, 17.2) - in an election round only while their
 *   candidate is still in it.
 *
 * Who could vote is frozen when a ballot opens, from the live tally.
 */
class GeneralMeetingVotingService
{
    public function open(GeneralMeetingAgendaItem $item, BallotMethod $method, ?User $by = null, bool $secret = false): GeneralMeetingBallot
    {
        if (! $item->type->isVoted()) {
            throw new InvalidArgumentException(__('This item has no vote.'));
        }

        if ($method === BallotMethod::ELECTRONIC && ! $item->generalMeeting->electronic_voting_open) {
            throw new InvalidArgumentException(__('Voting in the app isn\'t open for this meeting: the board has to open it with the invitation (art. 15.5).'));
        }

        if ($item->openBallot()) {
            throw new InvalidArgumentException(__('A vote on this item is already open.'));
        }

        $last = $item->lastBallot();

        if ($last?->outcome === BallotOutcome::LOT_NEEDED) {
            throw new InvalidArgumentException(__('Record the drawing of lots first.'));
        }

        if ($item->type === AgendaItemType::ELECTION) {
            if ($last?->outcome === BallotOutcome::ELECTED) {
                throw new InvalidArgumentException(__('Someone is already elected on this item.'));
            }

            $candidates = $last ? $this->nextCandidateIds($last) : $item->candidates()->pluck('id')->all();

            if ($candidates === []) {
                throw new InvalidArgumentException(__('Add the candidates first.'));
            }

            if ($method === BallotMethod::ACCLAMATION && count($candidates) !== 1) {
                throw new InvalidArgumentException(__('Acclamation only works with one candidate.'));
            }
        }

        $meeting = $item->generalMeeting;
        $tally = $meeting->tally();

        return $item->ballots()->create([
            'round' => ($last?->round ?? 0) + 1,
            'method' => $method,
            'is_secret' => $method === BallotMethod::ELECTRONIC && $secret,
            'candidate_ids' => $candidates ?? null,
            'slots' => $method->hasSlots() ? $this->liveSlots($item) : null,
            'eligible_votes' => $tally['votes'],
            'present_members' => $tally['present'],
            'represented_members' => $tally['present'] + $tally['proxy_votes'],
            'members_total' => GeneralMeeting::votingMembersCount(),
            'opened_at' => now(),
            'recorded_by' => $by?->id,
        ]);
    }

    /**
     * Records the room's numbers - for, against, blank, invalid, or votes
     * per candidate id for an election - and decides. Votes by mail are
     * added on top; they aren't part of $room.
     *
     * @param  array{for?: int, against?: int, blank?: int, invalid?: int, candidates?: array<int|string, int>}  $room
     */
    public function record(GeneralMeetingBallot $ballot, array $room, ?User $by = null): GeneralMeetingBallot
    {
        $this->assertOpen($ballot);
        $isElection = $ballot->agendaItem->type === AgendaItemType::ELECTION;

        $room = [
            'for' => $isElection ? null : (int) ($room['for'] ?? 0),
            'against' => $isElection ? null : (int) ($room['against'] ?? 0),
            'blank' => (int) ($room['blank'] ?? 0),
            'invalid' => (int) ($room['invalid'] ?? 0),
            'candidates' => $isElection
                ? collect($ballot->candidate_ids)->mapWithKeys(fn (int $id) => [$id => (int) ($room['candidates'][$id] ?? 0)])->all()
                : null,
        ];

        $inRoom = $room['blank'] + $room['invalid'] + ($isElection ? array_sum($room['candidates']) : $room['for'] + $room['against']);
        $max = $this->maxRoomVotes($ballot);

        if ($ballot->method !== BallotMethod::ACCLAMATION && $inRoom > $max) {
            throw new InvalidArgumentException(__("That's :count votes in the room, but only :max could be cast there (the rest came by mail).", ['count' => $inRoom, 'max' => $max]));
        }

        return $this->close($ballot, $room, $by);
    }

    /**
     * A roll call: per voter (and per proxy they hold) what they voted.
     * Keys are "<voter id>" for their own vote and "<voter id>:<grantor id>"
     * for a proxy; values a VoteChoice value or "candidate:<id>". Missing
     * ones simply didn't vote.
     *
     * @param  array<string, string|null>  $votes
     */
    public function recordRollCall(GeneralMeetingBallot $ballot, array $votes, ?User $by = null): GeneralMeetingBallot
    {
        $this->assertOpen($ballot);
        $allowed = collect($this->rollCallSlots($ballot))->keyBy('key');
        $isElection = $ballot->agendaItem->type === AgendaItemType::ELECTION;

        return DB::transaction(function () use ($ballot, $votes, $allowed, $isElection, $by) {
            $room = ['for' => 0, 'against' => 0, 'blank' => 0, 'invalid' => 0, 'candidates' => array_fill_keys($ballot->candidate_ids ?? [], 0)];

            foreach (array_filter($votes, 'filled') as $key => $value) {
                $slot = $allowed->get((string) $key) ?? throw new InvalidArgumentException(__(":key can't vote in this ballot.", ['key' => $key]));
                $candidate = str_starts_with($value, 'candidate:') ? (int) substr($value, 10) : null;
                $choice = $candidate ? null : VoteChoice::from($value);

                if ($candidate !== null && ! array_key_exists($candidate, $room['candidates'])) {
                    throw new InvalidArgumentException(__('That candidate isn\'t on this ballot.'));
                }

                if ($isElection && $choice !== null && $choice !== VoteChoice::BLANK) {
                    throw new InvalidArgumentException(__('In an election, vote for a candidate or blank.'));
                }

                $ballot->votes()->create([
                    'voter_id' => $slot['voter_id'],
                    'on_behalf_of_id' => $slot['on_behalf_of_id'],
                    'choice' => $choice,
                    'candidate_id' => $candidate,
                ]);

                $candidate !== null ? $room['candidates'][$candidate]++ : $room[$choice->value]++;
            }

            if ($isElection) {
                $room['for'] = $room['against'] = null;
            } else {
                $room['candidates'] = null;
            }

            return $this->close($ballot, $room, $by);
        });
    }

    /**
     * Who can vote in a roll call or in the app, as frozen when the ballot
     * opened.
     *
     * @return list<array{key: string, voter_id: int, on_behalf_of_id: int|null, label: string}>
     */
    public function rollCallSlots(GeneralMeetingBallot $ballot): array
    {
        return $ballot->slots ?? $this->liveSlots($ballot->agendaItem);
    }

    /**
     * The open app votes $user can cast on $ballot (their own, and one per
     * proxy), and whether each is in already.
     *
     * @return list<array{key: string, on_behalf_of: string|null, voted: bool}>
     */
    public function slotsFor(GeneralMeetingBallot $ballot, User $user): array
    {
        $voted = $ballot->participations()->where('voter_id', $user->id)->pluck('slot')->all();
        $slots = collect($this->rollCallSlots($ballot))->where('voter_id', $user->id);
        $names = User::query()->whereKey($slots->pluck('on_behalf_of_id')->filter())->pluck('name', 'id');

        return $slots
            ->map(fn (array $slot) => [
                'key' => $slot['key'],
                'on_behalf_of' => $slot['on_behalf_of_id'] ? ($names[$slot['on_behalf_of_id']] ?? null) : null,
                'voted' => in_array($slot['key'], $voted, true),
            ])
            ->values()
            ->all();
    }

    /**
     * What can be voted: a VoteChoice value, or "candidate:<id>" and blank
     * in an election.
     *
     * @return array<string, string>
     */
    public function options(GeneralMeetingBallot $ballot): array
    {
        if ($ballot->candidate_ids === null) {
            return collect(VoteChoice::cases())->mapWithKeys(fn (VoteChoice $choice) => [$choice->value => $choice->getLabel()])->all();
        }

        $names = GeneralMeetingCandidate::query()->whereKey($ballot->candidate_ids)->pluck('name', 'id');

        return [
            ...collect($ballot->candidate_ids)->mapWithKeys(fn (int $id) => ["candidate:{$id}" => $names[$id] ?? '?'])->all(),
            VoteChoice::BLANK->value => VoteChoice::BLANK->getLabel(),
        ];
    }

    /**
     * A vote in the app (art. 15.5): $user casts $slot - their own vote or
     * one for a member who gave them a proxy - while they're at the meeting,
     * in the room or online. Once per slot; in a secret ballot the vote isn't
     * tied to anyone.
     */
    public function cast(GeneralMeetingBallot $ballot, User $user, string $slot, string $value): void
    {
        $this->assertOpen($ballot);

        if ($ballot->method !== BallotMethod::ELECTRONIC) {
            throw new InvalidArgumentException(__('This vote isn\'t held in the app.'));
        }

        $mine = collect($this->rollCallSlots($ballot))->firstWhere('key', $slot);

        if (! $mine || $mine['voter_id'] !== $user->id) {
            throw new InvalidArgumentException(__('You can\'t cast that vote.'));
        }

        if (! $ballot->agendaItem->generalMeeting->attendances()->where('user_id', $user->id)->whereNull('left_at')->exists()) {
            throw new InvalidArgumentException(__('Join the meeting first: in the room, or online in the app.'));
        }

        [$choice, $candidate] = $this->parse($ballot, $value);

        DB::transaction(function () use ($ballot, $user, $slot, $mine, $choice, $candidate) {
            $ballot->newQuery()->whereKey($ballot->id)->lockForUpdate()->first();

            if ($ballot->participations()->where('slot', $slot)->exists()) {
                throw new InvalidArgumentException(__('That vote is in already.'));
            }

            $ballot->participations()->create(['slot' => $slot, 'voter_id' => $user->id]);
            $ballot->votes()->create([
                'source' => GeneralMeetingBallotVote::SOURCE_APP,
                'voter_id' => $ballot->is_secret ? null : $mine['voter_id'],
                'on_behalf_of_id' => $ballot->is_secret ? null : $mine['on_behalf_of_id'],
                'choice' => $choice,
                'candidate_id' => $candidate,
            ]);
        });
    }

    /**
     * Ends a vote in the app: counts what came in, plus $paper - votes on
     * paper from those who couldn't use the app - and decides.
     *
     * @param  array{blank?: int, invalid?: int, for?: int, against?: int, candidates?: array<int|string, int>}  $paper
     */
    public function closeElectronic(GeneralMeetingBallot $ballot, array $paper = [], ?User $by = null): GeneralMeetingBallot
    {
        $this->assertOpen($ballot);
        $app = $this->appTotals($ballot);

        return $this->record($ballot, [
            'for' => $app['for'] + (int) ($paper['for'] ?? 0),
            'against' => $app['against'] + (int) ($paper['against'] ?? 0),
            'blank' => $app['blank'] + (int) ($paper['blank'] ?? 0),
            'invalid' => (int) ($paper['invalid'] ?? 0),
            'candidates' => collect($ballot->candidate_ids ?? [])->mapWithKeys(fn (int $id) => [$id => ($app['candidates'][$id] ?? 0) + (int) ($paper['candidates'][$id] ?? 0)])->all(),
        ], $by);
    }

    /**
     * The votes in the app so far.
     *
     * @return array{for: int, against: int, blank: int, candidates: array<int, int>, count: int}
     */
    public function appTotals(GeneralMeetingBallot $ballot): array
    {
        $votes = $ballot->votes()->where('source', GeneralMeetingBallotVote::SOURCE_APP)->get();

        return [
            'for' => $votes->where('choice', VoteChoice::FOR)->count(),
            'against' => $votes->where('choice', VoteChoice::AGAINST)->count(),
            'blank' => $votes->where('choice', VoteChoice::BLANK)->count(),
            'candidates' => $votes->whereNotNull('candidate_id')->countBy('candidate_id')->all(),
            'count' => $votes->count(),
        ];
    }

    /**
     * @return array{0: VoteChoice|null, 1: int|null}
     */
    private function parse(GeneralMeetingBallot $ballot, string $value): array
    {
        if (! array_key_exists($value, $this->options($ballot))) {
            throw new InvalidArgumentException(__('That isn\'t one of the choices.'));
        }

        return str_starts_with($value, 'candidate:') ? [null, (int) substr($value, 10)] : [VoteChoice::from($value), null];
    }

    /**
     * Who can vote right now: every member with a vote at the meeting (in
     * the room or online, unless they voted on the item by mail), and once
     * more for each proxy they hold for a member who isn't here.
     *
     * @return list<array{key: string, voter_id: int, on_behalf_of_id: int|null, label: string}>
     */
    private function liveSlots(GeneralMeetingAgendaItem $item): array
    {
        $meeting = $item->generalMeeting;
        $present = $meeting->presentUserIds();
        $mailed = $this->mailedVoterIds($item);
        $voters = User::query()
            ->whereIn('id', $meeting->attendances()->whereNull('left_at')->where('has_voting_rights', true)->pluck('user_id'))
            ->whereNotIn('id', $mailed)
            ->orderBy('name')
            ->get();
        $proxies = $meeting->proxies()->whereNotIn('grantor_id', $present)->with('grantor')->get()->groupBy('proxy_id');

        $slots = [];

        foreach ($voters as $voter) {
            $slots[] = ['key' => (string) $voter->id, 'voter_id' => $voter->id, 'on_behalf_of_id' => null, 'label' => $voter->name];

            foreach ($proxies->get($voter->id, collect()) as $proxy) {
                if (! in_array($proxy->grantor_id, $mailed, true)) {
                    $slots[] = ['key' => "{$voter->id}:{$proxy->grantor_id}", 'voter_id' => $voter->id, 'on_behalf_of_id' => $proxy->grantor_id, 'label' => __(':name, for :grantor', ['name' => $voter->name, 'grantor' => $proxy->grantor->name])];
                }
            }
        }

        return $slots;
    }

    /**
     * Settles a tie by lot (art. 17.5): between the last two, $candidate is
     * elected; otherwise $candidate is the one of the lowest who drops out.
     */
    public function recordLot(GeneralMeetingBallot $ballot, GeneralMeetingCandidate $candidate): GeneralMeetingBallot
    {
        if ($ballot->outcome !== BallotOutcome::LOT_NEEDED) {
            throw new InvalidArgumentException(__('This ballot doesn\'t need lots.'));
        }

        [$mode, $tied] = $this->lot($ballot);

        if (! in_array($candidate->id, $tied, true)) {
            throw new InvalidArgumentException(__('Only one of the tied candidates can come out of the lot.'));
        }

        $ballot->update($mode === 'elect'
            ? ['outcome' => BallotOutcome::ELECTED, 'elected_candidate_id' => $candidate->id, 'decided_by_lot' => true]
            : ['outcome' => BallotOutcome::NEXT_ROUND, 'eliminated_candidate_id' => $candidate->id, 'decided_by_lot' => true]);

        return $ballot;
    }

    /**
     * What the lot is for: 'elect' between the last two, or 'eliminate'
     * one of those tied for the fewest votes, and who's in it.
     *
     * @return array{0: 'elect'|'eliminate', 1: list<int>}
     */
    public function lot(GeneralMeetingBallot $ballot): array
    {
        $votes = $this->totals($ballot)['candidates'];

        if (count($votes) === 2) {
            return ['elect', array_keys($votes)];
        }

        $withVotes = array_filter($votes);
        $fewest = min($withVotes);

        return ['eliminate', array_keys(array_filter($withVotes, fn (int $count) => $count === $fewest))];
    }

    /**
     * The numbers of a ballot: the room's plus those sent by mail, and the
     * mail part on its own.
     *
     * @return array{for: int, against: int, blank: int, invalid: int, candidates: array<int, int>, cast: int, mail: array{for: int, against: int, blank: int, candidates: array<int, int>, voters: int}}
     */
    public function totals(GeneralMeetingBallot $ballot): array
    {
        $mail = $this->mailTotals($ballot);
        $candidates = [];

        foreach ($ballot->candidate_ids ?? [] as $id) {
            $candidates[$id] = (int) ($ballot->room_candidate_votes[$id] ?? 0) + ($mail['candidates'][$id] ?? 0);
        }

        $for = (int) $ballot->room_for + $mail['for'];
        $against = (int) $ballot->room_against + $mail['against'];

        return [
            'for' => $for,
            'against' => $against,
            'blank' => (int) $ballot->room_blank + $mail['blank'],
            'invalid' => (int) $ballot->room_invalid,
            'candidates' => $candidates,
            'cast' => $ballot->candidate_ids !== null ? array_sum($candidates) : $for + $against,
            'mail' => $mail,
        ];
    }

    /**
     * One line for the admin, the app and the minutes.
     */
    public function summary(GeneralMeetingBallot $ballot): string
    {
        if ($ballot->isOpen()) {
            $app = $ballot->method === BallotMethod::ELECTRONIC
                ? ', '.__(':count of :total in the app so far', ['count' => $ballot->participations()->count(), 'total' => count($ballot->slots ?? [])])
                : '';

            return __('Round :round: open, :votes votes in the room or by mail', ['round' => $ballot->round, 'votes' => $ballot->eligible_votes]).$app;
        }

        $outcome = $ballot->outcome->getLabel();

        if ($ballot->method === BallotMethod::ACCLAMATION) {
            return __(':outcome by acclamation', ['outcome' => $outcome]);
        }

        $totals = $this->totals($ballot);
        $mail = $totals['mail']['voters'] ? ', '.__(':count by mail', ['count' => $totals['mail']['voters']]) : '';

        if ($ballot->candidate_ids !== null) {
            $names = GeneralMeetingCandidate::query()->whereKey(array_keys($totals['candidates']))->pluck('name', 'id');
            $line = collect($totals['candidates'])->map(fn (int $count, int $id) => ($names[$id] ?? '?').' '.$count)->join(', ');
            $who = match ($ballot->outcome) {
                BallotOutcome::ELECTED => ': '.$ballot->electedCandidate?->name.($ballot->decided_by_lot ? ' ('.__('by lot').')' : ''),
                BallotOutcome::NEXT_ROUND => $ballot->eliminatedCandidate ? ', '.$ballot->eliminatedCandidate->name.' '.__('drops out').($ballot->decided_by_lot ? ' ('.__('by lot').')' : '') : '',
                default => '',
            };

            return __('Round :round', ['round' => $ballot->round]).": {$outcome}{$who} ({$line}; ".__(':count blank', ['count' => $totals['blank']])."{$mail})";
        }

        return "{$outcome}: ".__(':for for, :against against, :blank blank', ['for' => $totals['for'], 'against' => $totals['against'], 'blank' => $totals['blank']]).$mail;
    }

    /**
     * Votes the room can still cast: everyone who could vote, minus those
     * who already did by mail.
     */
    private function maxRoomVotes(GeneralMeetingBallot $ballot): int
    {
        return max(0, $ballot->eligible_votes - count($this->mailedVoterIds($ballot->agendaItem)));
    }

    /**
     * @return list<int>
     */
    private function mailedVoterIds(GeneralMeetingAgendaItem $item): array
    {
        return $item->advanceChoices()
            ->join('general_meeting_advance_votes', 'general_meeting_advance_votes.id', '=', 'general_meeting_advance_choices.advance_vote_id')
            ->pluck('general_meeting_advance_votes.user_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array{for: int, against: int, blank: int, candidates: array<int, int>, voters: int}
     */
    private function mailTotals(GeneralMeetingBallot $ballot): array
    {
        $choices = $ballot->agendaItem->advanceChoices()->get();
        $inRound = $ballot->candidate_ids ?? [];
        $candidates = [];
        $voters = 0;

        foreach ($choices as $choice) {
            if ($choice->candidate_id !== null) {
                // A candidate who dropped out: that vote isn't cast this round.
                if (in_array($choice->candidate_id, $inRound, true)) {
                    $candidates[$choice->candidate_id] = ($candidates[$choice->candidate_id] ?? 0) + 1;
                    $voters++;
                }

                continue;
            }

            $voters++;
        }

        return [
            'for' => $choices->where('choice', VoteChoice::FOR)->count(),
            'against' => $choices->where('choice', VoteChoice::AGAINST)->count(),
            'blank' => $choices->where('choice', VoteChoice::BLANK)->count(),
            'candidates' => $candidates,
            'voters' => $voters,
        ];
    }

    /**
     * @param  array{for: int|null, against: int|null, blank: int, invalid: int, candidates: array<int, int>|null}  $room
     */
    private function close(GeneralMeetingBallot $ballot, array $room, ?User $by): GeneralMeetingBallot
    {
        $ballot->fill([
            'room_for' => $room['for'],
            'room_against' => $room['against'],
            'room_blank' => $room['blank'],
            'room_invalid' => $room['invalid'],
            'room_candidate_votes' => $room['candidates'],
            'closed_at' => now(),
            'recorded_by' => $by?->id ?? $ballot->recorded_by,
        ]);

        $ballot->fill($this->decide($ballot))->save();

        return $ballot;
    }

    /**
     * @return array{outcome: BallotOutcome, elected_candidate_id?: int|null, eliminated_candidate_id?: int|null}
     */
    private function decide(GeneralMeetingBallot $ballot): array
    {
        $item = $ballot->agendaItem;
        $quorumMissed = $item->type->needsQualifiedMajority()
            && ! $item->is_second_meeting
            && $ballot->represented_members * 3 < $ballot->members_total * 2;

        if ($ballot->method === BallotMethod::ACCLAMATION) {
            if ($quorumMissed) {
                return ['outcome' => BallotOutcome::NO_QUORUM];
            }

            return $ballot->candidate_ids !== null
                ? ['outcome' => BallotOutcome::ELECTED, 'elected_candidate_id' => $ballot->candidate_ids[0]]
                : ['outcome' => BallotOutcome::ADOPTED];
        }

        $totals = $this->totals($ballot);

        if ($ballot->candidate_ids === null) {
            if ($quorumMissed) {
                return ['outcome' => BallotOutcome::NO_QUORUM];
            }

            $adopted = $item->type->needsQualifiedMajority()
                ? $totals['cast'] > 0 && $totals['for'] * 3 >= $totals['cast'] * 2
                : $totals['cast'] < $totals['for'] * 2;

            return ['outcome' => $adopted ? BallotOutcome::ADOPTED : BallotOutcome::REJECTED];
        }

        $votes = $totals['candidates'];

        foreach ($votes as $id => $count) {
            if ($count * 2 > $totals['cast']) {
                return ['outcome' => BallotOutcome::ELECTED, 'elected_candidate_id' => $id];
            }
        }

        // The second vote is between everyone again; only revotes drop someone.
        if ($ballot->round === 1 || $totals['cast'] === 0) {
            return ['outcome' => BallotOutcome::NEXT_ROUND];
        }

        if (count($votes) === 2) {
            return ['outcome' => BallotOutcome::LOT_NEEDED];
        }

        $withVotes = array_filter($votes);
        $fewest = array_keys($withVotes, min($withVotes), true);

        return count($fewest) > 1
            ? ['outcome' => BallotOutcome::LOT_NEEDED]
            : ['outcome' => BallotOutcome::NEXT_ROUND, 'eliminated_candidate_id' => $fewest[0]];
    }

    /**
     * Who's on the next ballot after $last: everyone again after the first
     * vote; after that only those who got votes, minus whoever dropped out.
     *
     * @return list<int>
     */
    private function nextCandidateIds(GeneralMeetingBallot $last): array
    {
        if ($last->round === 1) {
            return $last->candidate_ids;
        }

        $votes = $this->totals($last)['candidates'];
        $next = array_keys(array_filter($votes, fn (int $count, int $id) => $count > 0 && $id !== $last->eliminated_candidate_id, ARRAY_FILTER_USE_BOTH));

        return $next === [] ? $last->candidate_ids : $next;
    }

    private function assertOpen(GeneralMeetingBallot $ballot): void
    {
        if (! $ballot->isOpen()) {
            throw new InvalidArgumentException(__('This vote is already closed.'));
        }
    }
}
