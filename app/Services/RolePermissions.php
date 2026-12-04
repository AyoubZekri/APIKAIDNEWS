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

    /** Any of these rights ([section, action] pairs) */
    public static function canAny(?User $user, array $rights): bool
    {
        foreach ($rights as [$section, $action]) {
            if (self::can($user, $section, $action)) {
                return true;
            }
        }

        return false;
    }

    /** Stops the request (403) without any of these rights */
    public static function require(?User $user, array $rights): void
    {
        abort_unless(self::canAny($user, $rights), 403, 'ليست لديك صلاحية');
    }

    /** The members and their accounts are seen from «الأعضاء» or «إدارة المستخدمين» */
    public const SEE_USERS = [['members', 'view'], ['usersAndRoles', 'view'], ['usersAndRoles', 'viewUsers']];

    /** The roles are seen from «إدارة المستخدمين», and listed in a member's form */
    public const SEE_ROLES = [['usersAndRoles', 'view'], ['usersAndRoles', 'viewRoles'], ['members', 'view']];
}
