<?php

namespace App\Models;

use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission as SpatiePermission;
use WeakReference;

/**
 * Spatie's permission, with a quick lookup by name.
 *
 * Every permission check ($user->can('ViewAny:User'), and also each policy
 * ability like 'viewAny' that Spatie's gate hook tries first) looks the
 * permission up by name. Spatie does that by walking all ~300 cached
 * permissions and reading two attributes off each one, and an admin page
 * makes a few hundred checks: that walk was most of a page's PHP time.
 * This keeps an index by guard and name next to Spatie's own cached
 * collection and rebuilds it whenever Spatie reloads that collection.
 */
class Permission extends SpatiePermission
{
    /** @var array<string, array<string, PermissionContract>> */
    private static array $byName = [];

    /**
     * The first permission of the collection the index was built from:
     * Spatie hydrates fresh objects whenever it reloads (after any change
     * to permissions or roles), so a different first object means rebuild.
     *
     * @var WeakReference<PermissionContract>|null
     */
    private static ?WeakReference $indexedFrom = null;

    protected static function getPermission(array $params = []): ?PermissionContract
    {
        if (count($params) !== 2 || ! is_string($params['name'] ?? null) || ! is_string($params['guard_name'] ?? null)) {
            return parent::getPermission($params);
        }

        // Cheap: the first of Spatie's (loaded or freshly loaded) collection.
        $first = static::getPermissions([], true)->first();

        if ($first === null) {
            return null;
        }

        if (self::$indexedFrom?->get() !== $first) {
            self::$byName = [];

            foreach (static::getPermissions() as $permission) {
                // First one wins, as with Spatie's own walk.
                self::$byName[$permission->guard_name][$permission->name] ??= $permission;
            }

            self::$indexedFrom = WeakReference::create($first);
        }

        return self::$byName[$params['guard_name']][$params['name']] ?? null;
    }
}
