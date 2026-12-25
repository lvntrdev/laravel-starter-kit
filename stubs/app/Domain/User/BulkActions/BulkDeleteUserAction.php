<?php

namespace App\Domain\User\BulkActions;

use App\Domain\User\Actions\DeleteUserAction;
use App\Http\BulkActions\BulkDeleteAction;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * User domain bulk delete.
 *
 * The rules are not repeated here: every item goes through UserPolicy@delete,
 * so the bulk endpoint is never a wider door than the single one.
 *
 * Soft-delete: User model uses SoftDeletes — $user->delete() soft-deletes.
 * Hard-delete: Not performed here. If hard-delete is needed, a separate
 * BulkForceDeleteUserAction should be created.
 *
 * @extends BulkDeleteAction<User>
 */
class BulkDeleteUserAction extends BulkDeleteAction
{
    /**
     * Filter to items the actor may delete.
     *
     * Items excluded here are silently skipped and counted as "skipped"
     * in the response — never treated as errors.
     *
     * @param  Collection<int, User>  $items
     * @return Collection<int, User>
     */
    public function authorize(Authenticatable $user, Collection $items): Collection
    {
        /** @var User $user */
        $items->loadMissing(['roles.permissions', 'permissions']);

        // The self check stays here: Gate::before lets system_admin past the policy.
        return $items->filter(
            fn (User $target): bool => ! $user->is($target) && $user->can('delete', $target),
        )->values();
    }

    /**
     * Same door as the single delete, so the audit event fires per item.
     */
    protected function deleteItem(Model $model): void
    {
        /** @var User $model */
        app(DeleteUserAction::class)->execute($model, ($id = Auth::id()) === null ? null : (string) $id);
    }
}
