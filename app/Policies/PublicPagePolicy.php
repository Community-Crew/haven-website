<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PublicPage;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class PublicPagePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:PublicPage');
    }

    public function view(AuthUser $authUser, PublicPage $publicPage): bool
    {
        return $authUser->can('View:PublicPage');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:PublicPage');
    }

    public function update(AuthUser $authUser, PublicPage $publicPage): bool
    {
        return $authUser->can('Update:PublicPage');
    }

    public function delete(AuthUser $authUser, PublicPage $publicPage): bool
    {
        return $authUser->can('Delete:PublicPage');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:PublicPage');
    }

    public function restore(AuthUser $authUser, PublicPage $publicPage): bool
    {
        return $authUser->can('Restore:PublicPage');
    }

    public function forceDelete(AuthUser $authUser, PublicPage $publicPage): bool
    {
        return $authUser->can('ForceDelete:PublicPage');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:PublicPage');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:PublicPage');
    }

    public function replicate(AuthUser $authUser, PublicPage $publicPage): bool
    {
        return $authUser->can('Replicate:PublicPage');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:PublicPage');
    }
}
