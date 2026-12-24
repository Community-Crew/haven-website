<?php

namespace App\Services;

use App\Enums\AttendanceCapacity;
use App\Enums\MembershipStatus;
use App\Models\GeneralMeeting;
use App\Models\GeneralMeetingAdvanceVote;
use App\Models\GeneralMeetingAttendance;
use App\Models\GeneralMeetingProxy;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Checking people in and out of a general meeting (ALV) with their Haven
 * pass: the first scan is arriving, the next one leaving, and a scan after
 * that is coming back.
 *
 * Who gets in follows the statutes: active members (art. 15.1), and a
 * suspended member only at the meeting that handles their appeal (art.
 * 6.8), without a vote. Others with access - board members who aren't
 * members, the advisory council, the financial committee, guests the board
 * admits (art. 15.2) - are added by hand in the admin and never vote.
 *
 * The scanner page re-reads a pass a few seconds after a result, so a scan
 * that follows the last one for the same person within GRACE_SECONDS is
 * taken as the same scan, not as leaving straight away.
 */
class GeneralMeetingService
{
    public const GRACE_SECONDS = 60;

    public function __construct(protected MemberCardService $passes) {}

    /**
     * @return array{result: 'arrived'|'left'|'already_arrived'|'already_left'|'not_member'|'suspended'|'invalid'|'expired', capacity: string|null, name: string|null, member_number: int|null, has_voting_rights: bool|null, voted_in_advance: bool, advance_items: list<string>, proxies_for: list<string>, photo_url: string|null, tally: array<string, int>}
     */
    public function scan(GeneralMeeting $meeting, string $scanned, ?User $scannedBy = null): array
    {
        [$pass, $user] = $this->passes->resolve($scanned);

        if ($pass !== 'valid') {
            return $this->result($meeting, $pass, $user, $scannedBy);
        }

        [$capacity, $membership] = $this->admission($meeting, $user);

        if ($capacity === null) {
            $suspended = $user->currentMembership?->status === MembershipStatus::SUSPENDED;

            return $this->result($meeting, $suspended ? 'suspended' : 'not_member', $user, $scannedBy);
        }

        $result = DB::transaction(function () use ($meeting, $user, $capacity, $membership, $scannedBy) {
            $last = $meeting->attendances()->where('user_id', $user->id)->latest('arrived_at')->latest('id')->lockForUpdate()->first();

            // Followed online, now at the door: from here on in the room.
            if ($last && $last->left_at === null && $last->is_remote) {
                $last->update(['left_at' => now()]);
                $this->createAttendance($meeting, $user, $capacity, $membership, $scannedBy);

                return 'arrived';
            }

            if ($last && $last->left_at === null) {
                if ($last->arrived_at->diffInSeconds(now()) < self::GRACE_SECONDS) {
                    return 'already_arrived';
                }

                $last->update(['left_at' => now()]);

                return 'left';
            }

            if ($last && $last->left_at->diffInSeconds(now()) < self::GRACE_SECONDS) {
                return 'already_left';
            }

            $this->createAttendance($meeting, $user, $capacity, $membership, $scannedBy);

            return 'arrived';
        });

        return $this->result($meeting, $result, $user, $scannedBy, $capacity);
    }

    /**
     * Checks a member (or a suspended member for their appeal) in by hand,
     * for someone without their phone.
     */
    public function arriveManually(GeneralMeeting $meeting, User $user, ?User $recordedBy = null): GeneralMeetingAttendance
    {
        [$capacity, $membership] = $this->admission($meeting, $user);

        if ($capacity === null) {
            throw new InvalidArgumentException(__(":name isn't an active member, and no appeal of theirs is on this meeting's agenda.", ['name' => $user->name]));
        }

        $open = $meeting->attendances()->where('user_id', $user->id)->whereNull('left_at')->first();

        return $open ?? $this->createAttendance($meeting, $user, $capacity, $membership, $recordedBy);
    }

    /**
     * Taking part online through the app (art. 15.5), when the board opened
     * that for the meeting: identified by their own account, following the
     * meeting on its stream. Someone already in the room stays there.
     */
    public function joinRemotely(GeneralMeeting $meeting, User $user): GeneralMeetingAttendance
    {
        if (! $meeting->remoteAttendanceIsOpen()) {
            throw new InvalidArgumentException(__('Taking part online isn\'t open for this meeting right now.'));
        }

        [$capacity, $membership] = $this->admission($meeting, $user);

        if ($capacity === null) {
            throw new InvalidArgumentException(__('Only members can take part.'));
        }

        return DB::transaction(function () use ($meeting, $user, $capacity, $membership) {
            $open = $meeting->attendances()->where('user_id', $user->id)->whereNull('left_at')->lockForUpdate()->first();

            return $open ?? $this->createAttendance($meeting, $user, $capacity, $membership, null, remote: true);
        });
    }

    /**
     * Stops following online. Returns false if they weren't online.
     */
    public function leaveRemotely(GeneralMeeting $meeting, User $user): bool
    {
        return $meeting->attendances()
            ->where('user_id', $user->id)
            ->whereNull('left_at')
            ->where('is_remote', true)
            ->update(['left_at' => now()]) > 0;
    }

    /**
     * Someone with access who isn't a member, added by hand: with an
     * account ($user) or just a name. Never with a vote.
     */
    public function arriveOther(GeneralMeeting $meeting, AttendanceCapacity $capacity, ?User $user, ?string $guestName, ?User $recordedBy = null): GeneralMeetingAttendance
    {
        if (in_array($capacity, [AttendanceCapacity::MEMBER, AttendanceCapacity::APPEAL], true)) {
            throw new InvalidArgumentException(__('Members and appeals are checked in as such.'));
        }

        if (! $user && blank($guestName)) {
            throw new InvalidArgumentException(__('Pick an account or fill in a name.'));
        }

        return $meeting->attendances()->create([
            'user_id' => $user?->id,
            'guest_name' => $user ? null : trim($guestName),
            'capacity' => $capacity,
            'arrived_at' => now(),
            'has_voting_rights' => false,
            'recorded_by' => $recordedBy?->id,
        ]);
    }

    /**
     * End of the meeting: everyone still in the room leaves now.
     */
    public function close(GeneralMeeting $meeting): int
    {
        return $meeting->attendances()->whereNull('left_at')->update(['left_at' => now()]);
    }

    /**
     * Why $proxy can't vote for $grantor at this meeting, or null if they can.
     */
    public function proxyProblem(GeneralMeeting $meeting, User $grantor, User $proxy, ?GeneralMeetingProxy $ignore = null): ?string
    {
        if ($grantor->is($proxy)) {
            return __('A member can\'t be their own proxy.');
        }

        if (! $this->passes->activeMembership($grantor)?->has_voting_rights) {
            return __(':name has no voting rights to give.', ['name' => $grantor->name]);
        }

        if (! $this->passes->activeMembership($proxy)?->has_voting_rights) {
            return __(":name has no voting rights, so can't vote for someone else either.", ['name' => $proxy->name]);
        }

        if ($meeting->advanceVotes()->where('user_id', $grantor->id)->exists()) {
            return __(':name already voted in advance by mail.', ['name' => $grantor->name]);
        }

        $others = $meeting->proxies()->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()));

        if ((clone $others)->where('grantor_id', $grantor->id)->exists()) {
            return __(':name already gave a proxy for this meeting.', ['name' => $grantor->name]);
        }

        if ((clone $others)->where('grantor_id', $proxy->id)->exists()) {
            return __(':name gave a proxy themselves for this meeting.', ['name' => $proxy->name]);
        }

        if ((clone $others)->where('proxy_id', $grantor->id)->exists()) {
            return __(':name already votes for someone else at this meeting.', ['name' => $grantor->name]);
        }

        $max = $meeting->max_proxies_per_member;

        if ($max !== null && (clone $others)->where('proxy_id', $proxy->id)->count() >= $max) {
            return trans_choice(':name already holds :count proxy, the most allowed.|:name already holds :count proxies, the most allowed.', $max, ['name' => $proxy->name]);
        }

        return null;
    }

    /**
     * Why a mail with $user's votes, received at $receivedAt, can't count
     * (statutes art. 15.6), or null if it can.
     */
    public function advanceVoteProblem(GeneralMeeting $meeting, User $user, Carbon $receivedAt, ?GeneralMeetingAdvanceVote $ignore = null): ?string
    {
        if (! $meeting->advance_voting_open) {
            return __('Voting in advance isn\'t open for this meeting. The board has to open it in writing first (art. 15.6).');
        }

        if (! $this->passes->activeMembership($user)?->has_voting_rights) {
            return __(':name has no voting rights.', ['name' => $user->name]);
        }

        if ($receivedAt->lt($meeting->advanceVotingOpensAt())) {
            return __('Received too early: votes in advance count from :date (30 days before the meeting).', ['date' => $meeting->advanceVotingOpensAt()->translatedFormat('j F Y')]);
        }

        if ($receivedAt->gt($meeting->starts_at)) {
            return __('Received after the meeting started.');
        }

        $others = $meeting->advanceVotes()->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()));

        if ((clone $others)->where('user_id', $user->id)->exists()) {
            return __(":name's votes in advance are already recorded.", ['name' => $user->name]);
        }

        if ($meeting->proxies()->where('grantor_id', $user->id)->exists()) {
            return __(':name gave a proxy for this meeting. Remove that first, or the vote counts twice.', ['name' => $user->name]);
        }

        return null;
    }

    /**
     * In what capacity $user may come in, and their membership if any.
     *
     * @return array{0: AttendanceCapacity|null, 1: Membership|null}
     */
    private function admission(GeneralMeeting $meeting, User $user): array
    {
        if ($membership = $this->passes->activeMembership($user)) {
            return [AttendanceCapacity::MEMBER, $membership];
        }

        $current = $user->currentMembership;

        if ($current?->status === MembershipStatus::SUSPENDED && $meeting->appeals()->whereKey($user->id)->exists()) {
            return [AttendanceCapacity::APPEAL, $current];
        }

        return [null, null];
    }

    private function createAttendance(GeneralMeeting $meeting, User $user, AttendanceCapacity $capacity, ?Membership $membership, ?User $recordedBy, bool $remote = false): GeneralMeetingAttendance
    {
        return $meeting->attendances()->create([
            'user_id' => $user->id,
            'capacity' => $capacity,
            'is_remote' => $remote,
            'arrived_at' => now(),
            'member_number' => $membership?->member_number,
            // Suspended members have no vote (art. 15.3), also at their appeal.
            'has_voting_rights' => $capacity === AttendanceCapacity::MEMBER && $membership->has_voting_rights,
            'recorded_by' => $recordedBy?->id,
        ]);
    }

    /**
     * @return array{result: string, capacity: string|null, name: string|null, member_number: int|null, has_voting_rights: bool|null, voted_in_advance: bool, advance_items: list<string>, proxies_for: list<string>, photo_url: string|null, tally: array<string, int>}
     */
    private function result(GeneralMeeting $meeting, string $result, ?User $user, ?User $viewer, ?AttendanceCapacity $capacity = null): array
    {
        $membership = $user ? $this->passes->activeMembership($user) : null;

        return [
            'result' => $result,
            'capacity' => $capacity?->value,
            'name' => $user?->name,
            'member_number' => $membership?->member_number ?? ($capacity === AttendanceCapacity::APPEAL ? $user->currentMembership?->member_number : null),
            'has_voting_rights' => $user ? ($membership !== null && (bool) $membership->has_voting_rights) : null,
            'voted_in_advance' => $user !== null && $meeting->advanceVotes()->where('user_id', $user->id)->exists(),
            // The items their mail covers: they don't vote on those again.
            'advance_items' => $user
                ? $meeting->agendaItems()
                    ->whereHas('advanceChoices.advanceVote', fn ($query) => $query->where('user_id', $user->id))
                    ->pluck('title')
                    ->all()
                : [],
            'proxies_for' => $user
                ? $meeting->proxies()->where('proxy_id', $user->id)->with('grantor')->get()->map(fn (GeneralMeetingProxy $proxy) => $proxy->grantor->name)->all()
                : [],
            'photo_url' => $user?->photoUrlFor($viewer),
            'tally' => $meeting->tally(),
        ];
    }
}
