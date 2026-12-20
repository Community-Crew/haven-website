<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AgendaItem;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * On top of the permission itself, a planner without
 * ManageAllOrganisations:AgendaItem only reaches their own organisations'
 * activities (an external committee like café Meteor) - see
 * AgendaItem::scopeManageableBy().
 */
class AgendaItemPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AgendaItem');
    }

    public function view(AuthUser $authUser, AgendaItem $agendaItem): bool
    {
        return $authUser->can('View:AgendaItem') && $this->owns($authUser, $agendaItem);
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:AgendaItem')
            && $authUser instanceof User
            && (AgendaItem::managesAllOrganisations($authUser) || AgendaItem::planningOrganisationIdsFor($authUser) !== []);
    }

    public function update(AuthUser $authUser, AgendaItem $agendaItem): bool
    {
        return $authUser->can('Update:AgendaItem') && $this->owns($authUser, $agendaItem);
    }

    public function delete(AuthUser $authUser, AgendaItem $agendaItem): bool
    {
        return $authUser->can('Delete:AgendaItem') && $this->owns($authUser, $agendaItem);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:AgendaItem');
    }

    public function restore(AuthUser $authUser, AgendaItem $agendaItem): bool
    {
        return $authUser->can('Restore:AgendaItem') && $this->owns($authUser, $agendaItem);
    }

    public function forceDelete(AuthUser $authUser, AgendaItem $agendaItem): bool
    {
        return $authUser->can('ForceDelete:AgendaItem') && $this->owns($authUser, $agendaItem);
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:AgendaItem');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:AgendaItem');
    }

    public function replicate(AuthUser $authUser, AgendaItem $agendaItem): bool
    {
        return $authUser->can('Replicate:AgendaItem') && $this->owns($authUser, $agendaItem);
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:AgendaItem');
    }

    public function manageAllOrganisations(AuthUser $authUser): bool
    {
        return $authUser->can(AgendaItem::MANAGE_ALL_PERMISSION);
    }

    private function owns(AuthUser $authUser, AgendaItem $agendaItem): bool
    {
        return $authUser instanceof User && $agendaItem->isManageableBy($authUser);
    }
}
