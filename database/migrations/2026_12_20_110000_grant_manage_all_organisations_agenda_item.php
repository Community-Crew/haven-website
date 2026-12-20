<?php

use App\Models\AgendaItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Activities are now limited to the planner's own organisations unless they
 * hold ManageAllOrganisations:AgendaItem (see AgendaItem::scopeManageableBy).
 * Everyone who could already change activities keeps doing so for all of
 * them, so nothing changes for Haven's own board and commissions; only roles
 * set up from now on (like café Meteor's) start out limited.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::findOrCreate(AgendaItem::MANAGE_ALL_PERMISSION, 'web');
        $writes = ['Create:AgendaItem', 'Update:AgendaItem', 'Delete:AgendaItem'];

        Role::query()
            ->whereHas('permissions', fn ($query) => $query->whereIn('name', $writes))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        $modelHasPermissions = config('permission.table_names.model_has_permissions');
        $permissionKey = config('permission.column_names.permission_pivot_key') ?? 'permission_id';

        DB::table($modelHasPermissions)
            ->join('permissions', 'permissions.id', '=', "{$modelHasPermissions}.{$permissionKey}")
            ->whereIn('permissions.name', $writes)
            ->select("{$modelHasPermissions}.model_type", "{$modelHasPermissions}.".config('permission.column_names.model_morph_key'))
            ->distinct()
            ->get()
            ->each(fn ($row) => DB::table($modelHasPermissions)->insertOrIgnore([
                $permissionKey => $permission->id,
                'model_type' => $row->model_type,
                config('permission.column_names.model_morph_key') => $row->{config('permission.column_names.model_morph_key')},
            ]));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', AgendaItem::MANAGE_ALL_PERMISSION)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
