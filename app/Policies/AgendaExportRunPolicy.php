<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AgendaExportRun;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Runs belong to their export: whoever may see the export sees its runs,
 * whoever may change it may delete one. Runs are only ever made by the
 * export service, never through a form.
 */
class AgendaExportRunPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AgendaExport');
    }

    public function view(AuthUser $authUser, AgendaExportRun $run): bool
    {
        return $authUser->can('View:AgendaExport');
    }

    public function create(AuthUser $authUser): bool
    {
        return false;
    }

    public function update(AuthUser $authUser, AgendaExportRun $run): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, AgendaExportRun $run): bool
    {
        return $authUser->can('Update:AgendaExport');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
