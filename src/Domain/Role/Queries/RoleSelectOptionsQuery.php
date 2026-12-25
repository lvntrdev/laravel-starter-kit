<?php

namespace Lvntr\StarterKit\Domain\Role\Queries;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;

/**
 * Query: Return the roles the actor may assign, as select options.
 *
 * system_admin sees all roles.
 * Other users see only roles at their level or below (sort_order >= theirs)
 * whose every permission they hold themselves.
 */
class RoleSelectOptionsQuery
{
    /**
     * @return list<array{label: string, value: string, color: string|null}>
     */
    public function get(User $user): array
    {
        $query = Role::query()->with('permissions')->orderBy('sort_order');
        $held = null;

        if (! $user->hasRole(RoleEnum::SystemAdmin)) {
            $userMinSortOrder = $user->roles->min('sort_order');

            // Actor has no role at all (e.g. direct-permission user) — they
            // must not be able to assign any role. Casting null → 0 here
            // would open the hierarchy to every role including system_admin.
            if ($userMinSortOrder === null) {
                return [];
            }

            $query->where('sort_order', '>=', (int) $userMinSortOrder);

            // Rank is not privilege: a role created by system_admin gets the
            // bottom rank whatever it holds. Offer only roles whose every
            // permission the actor already has.
            $held = $user->getAllPermissions()->pluck('name');
        }

        $locale = app()->getLocale();

        return $query->get()
            ->filter(fn (Role $role): bool => $held === null || $role->permissions->pluck('name')->diff($held)->isEmpty())
            ->map(fn (Role $role) => [
                'label' => $role->display_name[$locale] ?? ucfirst(str_replace('_', ' ', $role->name)),
                'value' => $role->name,
                'color' => $role->color,
            ])->values()->all();
    }
}
