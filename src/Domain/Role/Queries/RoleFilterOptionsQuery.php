<?php

namespace Lvntr\StarterKit\Domain\Role\Queries;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;

/**
 * Query: Roles the actor can meet in the user list, for its filter and labels.
 *
 * Wider than RoleSelectOptionsQuery: it also names roles the actor may not
 * assign. Never validate an assignment against it.
 */
class RoleFilterOptionsQuery
{
    /**
     * @return list<array{label: string, value: string, color: string|null}>
     */
    public function get(User $user): array
    {
        $query = Role::query()->orderBy('sort_order');

        if (! $user->hasRole(RoleEnum::SystemAdmin)) {
            $rank = $user->roles->min('sort_order');

            // Without a role the list holds only users without one.
            if ($rank === null) {
                return [];
            }

            $query->where('sort_order', '>=', (int) $rank);
        }

        $locale = app()->getLocale();

        return $query->get()
            ->map(fn (Role $role) => [
                'label' => $role->display_name[$locale] ?? ucfirst(str_replace('_', ' ', $role->name)),
                'value' => $role->name,
                'color' => $role->color,
            ])->values()->all();
    }
}
