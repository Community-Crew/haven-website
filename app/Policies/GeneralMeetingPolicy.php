<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GeneralMeeting;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class GeneralMeetingPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:GeneralMeeting');
    }

    public function view(AuthUser $authUser, GeneralMeeting $generalMeeting): bool
    {
        return $authUser->can('View:GeneralMeeting');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:GeneralMeeting');
    }

    public function update(AuthUser $authUser, GeneralMeeting $generalMeeting): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }

    public function delete(AuthUser $authUser, GeneralMeeting $generalMeeting): bool
    {
        return $authUser->can('Delete:GeneralMeeting');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:GeneralMeeting');
    }
}
