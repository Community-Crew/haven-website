<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GeneralMeetingAttendance;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Part of its general meeting: whoever may see or run the meeting may see
 * or change this too.
 */
class GeneralMeetingAttendancePolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:GeneralMeeting');
    }

    public function view(AuthUser $authUser, GeneralMeetingAttendance $record): bool
    {
        return $authUser->can('View:GeneralMeeting');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }

    public function update(AuthUser $authUser, GeneralMeetingAttendance $record): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }

    public function delete(AuthUser $authUser, GeneralMeetingAttendance $record): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('Update:GeneralMeeting');
    }
}
