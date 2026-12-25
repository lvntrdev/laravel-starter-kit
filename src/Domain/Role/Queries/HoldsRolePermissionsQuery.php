<?php

namespace Lvntr\StarterKit\Domain\Role\Queries;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;

/**
 * Query: Check if a user holds every permission of the given role.
 *
 * Asked before a role is deleted or renamed. Rank does not answer it: a role
 * created by system_admin gets the bottom rank whatever it holds.
 */
class HoldsRolePermissionsQuery
{
    public function check(User $user, Role $role): bool
    {
        return $user->hasRole(RoleEnum::SystemAdmin)
            || $role->permissions->pluck('name')->diff($user->getAllPermissions()->pluck('name'))->isEmpty();
    }
}
