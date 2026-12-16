<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\QuestionTemplate;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class QuestionTemplatePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:QuestionTemplate');
    }

    public function view(AuthUser $authUser, QuestionTemplate $questionTemplate): bool
    {
        return $authUser->can('View:QuestionTemplate');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:QuestionTemplate');
    }

    public function update(AuthUser $authUser, QuestionTemplate $questionTemplate): bool
    {
        return $authUser->can('Update:QuestionTemplate');
    }

    public function delete(AuthUser $authUser, QuestionTemplate $questionTemplate): bool
    {
        return $authUser->can('Delete:QuestionTemplate');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:QuestionTemplate');
    }

    public function restore(AuthUser $authUser, QuestionTemplate $questionTemplate): bool
    {
        return $authUser->can('Restore:QuestionTemplate');
    }

    public function forceDelete(AuthUser $authUser, QuestionTemplate $questionTemplate): bool
    {
        return $authUser->can('ForceDelete:QuestionTemplate');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:QuestionTemplate');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:QuestionTemplate');
    }

    public function replicate(AuthUser $authUser, QuestionTemplate $questionTemplate): bool
    {
        return $authUser->can('Replicate:QuestionTemplate');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:QuestionTemplate');
    }
}
