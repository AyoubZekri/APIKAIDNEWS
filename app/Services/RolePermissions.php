<?php

namespace App\Services;

use App\Models\User;

/** Reads a user's rights: a full role may do everything, a partial one what its permissions say */
class RolePermissions
{
    public static function can(?User $user, string $section, string $action): bool
    {
        $role = $user?->effectiveRole();
        if (!$role) {
            return false;
        }
        if (strtolower((string) $role->type) === 'full') {
            return true;
        }
        $permissions = is_string($role->permissions) ? json_decode($role->permissions, true) : (array) $role->permissions;

        return ($permissions[$section][$action] ?? false) === true;
    }
}
