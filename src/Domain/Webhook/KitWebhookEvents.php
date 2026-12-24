<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook;

use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Eloquent\Model;
use Lvntr\StarterKit\Domain\Role\Events\RoleCreated;
use Lvntr\StarterKit\Domain\Role\Events\RoleUpdated;
use Lvntr\StarterKit\Domain\User\Events\UserCreated;
use Lvntr\StarterKit\Domain\User\Events\UserUpdated;

/**
 * The webhook events of the kit itself.
 *
 * Updates and deletes are read from the model events, because a profile edit and
 * an app's own code never raise the domain events. Only the fields named here are
 * sent, never toArray().
 */
class KitWebhookEvents
{
    private const USER_FIELDS = ['first_name', 'last_name', 'email', 'status'];

    private const ROLE_FIELDS = ['name', 'display_name'];

    public static function register(WebhookEventRegistry $registry): void
    {
        $registry->register('user.created', [...self::domainEvent(UserCreated::class), Registered::class], self::userCreated(...), 'sk-webhooks.events.user_created');
        $registry->register('user.updated', ['eloquent.updated: App\Models\User', ...self::domainEvent(UserUpdated::class)], self::userUpdated(...), 'sk-webhooks.events.user_updated');
        $registry->register('user.deleted', 'eloquent.deleted: App\Models\User', self::userDeleted(...), 'sk-webhooks.events.user_deleted');
        $registry->register('role.created', self::domainEvent(RoleCreated::class), self::roleCreated(...), 'sk-webhooks.events.role_created');
        $registry->register('role.updated', self::domainEvent(RoleUpdated::class), self::roleUpdated(...), 'sk-webhooks.events.role_updated');
        $registry->register('role.deleted', 'eloquent.deleted: App\Models\Role', self::roleDeleted(...), 'sk-webhooks.events.role_deleted');
    }

    /**
     * The event and its ejected copy: `sk:install` ejects the User and Role domains,
     * and their actions then raise the `App\Domain` classes. The payload methods take
     * any object for the same reason.
     *
     * @param  class-string  $event
     * @return list<string>
     */
    private static function domainEvent(string $event): array
    {
        return [$event, str_replace('Lvntr\StarterKit\\', 'App\\', $event)];
    }

    /**
     * @param  UserCreated|Registered  $event
     * @return array<string, mixed>|null
     */
    private static function userCreated(object $event): ?array
    {
        // Registered also fires for the accounts of another guard.
        return $event->user instanceof User ? self::user($event->user) : null;
    }

    /**
     * @param  User|UserUpdated  $event
     * @return array<string, mixed>|Closure|null
     */
    private static function userUpdated(object $event): array|Closure|null
    {
        if (! $event instanceof User) {
            return self::userRoleUpdated($event);
        }

        $changed = self::changedFields($event);

        if ($changed === []) {
            return null;
        }

        $data = self::user($event);

        // UpdateUserAction syncs the role after this event, in the same transaction.
        return static function () use ($event, $data, $changed): array {
            $roles = self::roles($event);

            if ($roles !== $data['roles']) {
                $changed[] = 'roles';
            }

            return [...$data, 'roles' => $roles, 'changed' => $changed];
        };
    }

    /**
     * Null when the model event of the same edit already reported it.
     *
     * @param  UserUpdated  $event
     * @return array<string, mixed>|null
     */
    private static function userRoleUpdated(object $event): ?array
    {
        // Both sides have to agree: changedFields also lists a field whose cast
        // value merely differs in type, and wasChanged() still knows an older save.
        $reported = array_intersect(self::changedFields($event->user), $event->changedFields);

        if ($reported !== [] || ! in_array('role', $event->changedFields, true)) {
            return null;
        }

        return [...self::user($event->user), 'changed' => ['roles']];
    }

    /** @return array<string, mixed>|null */
    private static function userDeleted(User $user): ?array
    {
        return self::wasReportedAsDeleted($user) ? null : self::user($user);
    }

    /**
     * @param  RoleCreated  $event
     * @return array<string, mixed>
     */
    private static function roleCreated(object $event): array
    {
        return [...self::fields($event->role, self::ROLE_FIELDS), 'permissions' => $event->permissions];
    }

    /**
     * @param  RoleUpdated  $event
     * @return array<string, mixed>
     */
    private static function roleUpdated(object $event): array
    {
        return [
            ...self::fields($event->role, self::ROLE_FIELDS),
            'permissions' => $event->permissions,
            'changed' => $event->changedFields,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function roleDeleted(Role $role): ?array
    {
        return self::wasReportedAsDeleted($role) ? null : self::fields($role, self::ROLE_FIELDS);
    }

    /** A force delete of a row that was already in the trash. */
    private static function wasReportedAsDeleted(Model $model): bool
    {
        return method_exists($model, 'isForceDeleting')
            && method_exists($model, 'trashed')
            && $model->isForceDeleting()
            && $model->trashed();
    }

    /** @return list<string> */
    private static function changedFields(User $user): array
    {
        return array_values(array_filter(self::USER_FIELDS, static fn (string $field): bool => $user->wasChanged($field)));
    }

    /** @return array<string, mixed> */
    private static function user(User $user): array
    {
        return [...self::fields($user, self::USER_FIELDS), 'roles' => self::roles($user)];
    }

    /** @return list<string> */
    private static function roles(User $user): array
    {
        return $user->roles()->pluck('name')->sort()->values()->all();
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function fields(Model $model, array $fields): array
    {
        // Not on the instance: a column default (`status` of a new registration)
        // or a column left out of the select.
        if (array_diff($fields, array_keys($model->getAttributes())) !== []) {
            $model = $model->fresh() ?? $model;
        }

        $known = $model->getAttributes();
        $data = ['id' => $model->getKey()];

        foreach ($fields as $field) {
            $data[$field] = array_key_exists($field, $known) ? $model->getAttribute($field) : null;
        }

        return $data;
    }
}
