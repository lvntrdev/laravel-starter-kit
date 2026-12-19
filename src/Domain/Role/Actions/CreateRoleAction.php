<?php

namespace Lvntr\StarterKit\Domain\Role\Actions;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Role\DTOs\RoleDTO;
use Lvntr\StarterKit\Domain\Role\Events\RoleCreated;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Spatie\Permission\Contracts\Role as RoleContract;

/**
 * Action: Create a new role with permissions.
 * Single-purpose action — receives a DTO, persists via Eloquent.
 * Dispatches RoleCreated event on success.
 */
class CreateRoleAction extends BaseAction
{
    /**
     * Execute the action.
     */
    public function execute(RoleDTO $dto): Role
    {
        $role = DB::transaction(function () use ($dto): Role {
            $role = Role::create($dto->toArray());
            $this->rankBelowCreator($role);
            $role->syncPermissions($dto->permissions);

            return $role;
        });

        // Snapshot the granted permissions HERE (synchronous, correct) so a
        // queued audit listener does not re-read a later pivot state.
        $permissions = $role->permissions()->pluck('name')->sort()->values()->all();

        RoleCreated::dispatch($role, $permissions, Auth::id());

        return $role;
    }

    /**
     * New roles land on the column default (the bottom rank). A creator who
     * sits on that rank too could never manage what they just created —
     * CanManageRoleQuery wants a strictly lower one — so theirs goes one below.
     */
    private function rankBelowCreator(RoleContract $role): void
    {
        $actor = Auth::user();

        if (! $role instanceof Role || ! $actor instanceof User || $actor->hasRole(RoleEnum::SystemAdmin)) {
            return;
        }

        $actorRank = $actor->roles->min('sort_order');
        $role->refresh();

        if ($actorRank !== null && $role->sort_order <= (int) $actorRank) {
            $role->forceFill(['sort_order' => (int) $actorRank + 1])->save();
        }
    }
}
