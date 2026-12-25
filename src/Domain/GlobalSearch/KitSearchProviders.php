<?php

namespace Lvntr\StarterKit\Domain\GlobalSearch;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\Role\Queries\CanManageRoleQuery;
use Lvntr\StarterKit\Domain\User\Queries\UserDatatableQuery;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;

/**
 * The record types the kit itself puts in the palette.
 */
class KitSearchProviders
{
    public static function register(GlobalSearchRegistry $registry): void
    {
        $registry->register('users', 'users.read', self::users(...), 'sk-menu.users', 'pi pi-user');
        $registry->register('roles', 'roles.read', self::roles(...), 'sk-menu.roles_permissions', 'pi pi-shield');
    }

    /**
     * Same visibility rule as the users table: a user the table hides from the
     * actor (higher rank) must not surface here either.
     *
     * @return list<array{title: string, subtitle: string, url: string}>
     */
    private static function users(string $term, User $actor): array
    {
        // The app's own copy of the table query, when it has one, may narrow the
        // list further (a branch, a tenant).
        $table = 'App\Domain\User\Queries\UserDatatableQuery';
        $table = is_callable([$table, 'applyVisibilityScope']) ? $table : UserDatatableQuery::class;

        $query = $table::applyVisibilityScope(User::query()->with(['roles.permissions', 'permissions']), $actor);
        DatatableQueryBuilder::applySearchWords($query, ['first_name', 'last_name', 'email'], $term);

        $mayEdit = $actor->can('users.update');

        return $query->orderBy('first_name')->limit(GlobalSearchRegistry::LIMIT)->get()
            ->map(static fn (User $user): array => [
                'title' => trim($user->first_name.' '.$user->last_name) ?: $user->email,
                'subtitle' => $user->email,
                'url' => self::url('users', $user, $mayEdit && $actor->can('update', $user)),
            ])
            ->all();
    }

    /**
     * @return list<array{title: string, subtitle: string|null, url: string}>
     */
    private static function roles(string $term, User $actor): array
    {
        $canManage = app(CanManageRoleQuery::class);
        $mayEdit = $actor->can('roles.update');
        $label = static fn (Role $role): ?string => $role->display_name[app()->getLocale()] ?? null;

        // display_name is JSON: LIKE on the column would match its locale keys.
        // ponytail: reads every role, an app has a handful; query the JSON path if that changes.
        return Role::query()->orderBy('sort_order')->get()
            ->filter(static fn (Role $role): bool => self::matches($term, $role->name.' '.$label($role)))
            ->take(GlobalSearchRegistry::LIMIT)
            ->map(static function (Role $role) use ($actor, $canManage, $mayEdit, $label): array {
                $label = $label($role);

                return [
                    'title' => $label ?: $role->name,
                    'subtitle' => $label ? $role->name : null,
                    'url' => self::url('roles', $role, $mayEdit && $canManage->check($actor, $role)),
                ];
            })
            ->values()
            ->all();
    }

    /** Every word of the term occurs in the text; case and accents do not matter. */
    public static function matches(string $term, string $text): bool
    {
        return Str::containsAll(Str::ascii($text), array_filter(explode(' ', Str::ascii($term))), ignoreCase: true);
    }

    /** The edit page when the actor may open it, the list otherwise. */
    private static function url(string $resource, User|Role $record, bool $mayEdit): string
    {
        return $mayEdit && Route::has("{$resource}.edit")
            ? route("{$resource}.edit", $record)
            : route("{$resource}.index");
    }
}
