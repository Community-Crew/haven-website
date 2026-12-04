<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Models\MemberType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The board's decision on a membership application, shared by the review
 * actions on the members table and the Verify members page. Records who
 * checked the ID and when; a copy or number of the ID is never stored.
 */
class MembershipReviewService
{
    /**
     * Everything the applicant has to do is done; it's up to the board now.
     */
    public function isReady(?Membership $membership): bool
    {
        return $membership?->status === MembershipStatus::PENDING
            && $membership->documents_accepted_at !== null
            && $membership->user->hasCompleteMemberDetails();
    }

    /**
     * Nobody reviews their own application.
     */
    public function canReview(?Membership $membership, ?User $reviewer): bool
    {
        return $membership?->status === MembershipStatus::PENDING
            && $reviewer !== null
            && $membership->user_id !== $reviewer->getKey()
            && $reviewer->can('update', $membership);
    }

    /**
     * Residents are members; former residents can only be beneficiaries.
     * Honorary types are appointed, never applied for.
     *
     * @return Collection<int, MemberType>
     */
    public function typesFor(?Membership $membership): Collection
    {
        return MemberType::query()
            ->where('is_active', true)
            ->where('is_honorary', false)
            ->where('is_beneficiary', (bool) $membership?->user->moved_out_at)
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * Applications the board can act on, oldest first.
     */
    public function readyQuery(): Builder
    {
        return Membership::query()
            ->readyForReview()
            ->with(['user.unit'])
            ->orderBy('documents_accepted_at');
    }

    /**
     * @param  string|null  $accessTag  raw tag/key UID, linked when given
     */
    public function approve(Membership $membership, MemberType $type, User $reviewer, ?string $accessTag = null): void
    {
        DB::transaction(function () use ($membership, $type, $reviewer, $accessTag) {
            $membership->markIdentityVerified($reviewer);
            $membership->update([
                'member_type_id' => $type->id,
                'has_voting_rights' => $type->has_voting_rights,
                'status' => MembershipStatus::ACTIVE,
                'joined_at' => $membership->joined_at ?? now()->toDateString(),
            ]);

            if (filled($accessTag)) {
                $membership->user->update(['access_tag_hash' => User::hashAccessTag($accessTag)]);
            }
        });
    }

    public function reject(Membership $membership): void
    {
        $membership->update([
            'status' => MembershipStatus::ENDED,
            'ended_at' => now()->toDateString(),
        ]);
    }

    public function accessTagTaken(string $tag, User $owner): bool
    {
        return User::query()
            ->where('access_tag_hash', User::hashAccessTag($tag))
            ->whereKeyNot($owner->getKey())
            ->exists();
    }
}
