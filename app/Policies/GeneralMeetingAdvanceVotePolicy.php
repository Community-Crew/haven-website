<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GeneralMeetingAdvanceVote;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Part of its general meeting: whoever may see or run the meeting may see
 * or change this too.
 */
class GeneralMeetingAdvanceVotePolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:GeneralMeeting');
    }

    public function view(AuthUser $authUser, GeneralMeetingAdvanceVote $record): bool
    {
        return $authUser->can('View:GeneralMeeting');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }

    public function update(AuthUser $authUser, GeneralMeetingAdvanceVote $record): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }

    public function delete(AuthUser $authUser, GeneralMeetingAdvanceVote $record): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }
}
