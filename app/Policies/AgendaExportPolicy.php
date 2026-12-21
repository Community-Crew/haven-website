<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AgendaExport;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class AgendaExportPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AgendaExport');
    }

    public function view(AuthUser $authUser, AgendaExport $agendaExport): bool
    {
        return $authUser->can('View:AgendaExport');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:AgendaExport');
    }

    public function update(AuthUser $authUser, AgendaExport $agendaExport): bool
    {
        return $authUser->can('Update:AgendaExport');
    }

    public function delete(AuthUser $authUser, AgendaExport $agendaExport): bool
    {
        return $authUser->can('Delete:AgendaExport');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:AgendaExport');
    }
}
