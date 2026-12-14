<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Sublet;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Sublets are part of managing users, so they follow the User permissions
 * rather than having their own.
 */
class SubletPolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:User');
    }

    public function view(AuthUser $authUser, Sublet $sublet): bool
    {
        return $authUser->can('View:User');
    }

    /**
     * The board, on a resident's behalf; residents create theirs in the app.
     */
    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Update:User');
    }

    public function update(AuthUser $authUser, Sublet $sublet): bool
    {
        return $authUser->can('Update:User');
    }

    public function delete(AuthUser $authUser, Sublet $sublet): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
