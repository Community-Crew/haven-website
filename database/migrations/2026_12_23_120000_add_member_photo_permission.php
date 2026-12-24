<?php

use App\Models\BoardPosition;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Member photos are for the board only. The board are the global positions
 * (no organisation; commission positions have one), so their roles get the
 * permission. Any other role has to be given it by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::findOrCreate(User::PHOTO_PERMISSION, 'web');

        Role::query()
            ->whereIn('id', BoardPosition::query()->whereNull('organisation_id')->whereNotNull('shield_role_id')->select('shield_role_id'))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', User::PHOTO_PERMISSION)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
