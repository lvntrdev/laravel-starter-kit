<?php

/*
|--------------------------------------------------------------------------
| Assigning roles — rank is not privilege
|--------------------------------------------------------------------------
|
| Every custom role gets the bottom rank, whatever it holds. An admin with
| users.create/update must not be able to hand out, take, or take over a role
| that can do more than they can, nor delete a user who holds one. Shipped migrations, routes, requests and
| policy over HTTP. The shipped seeder is not loaded: SeedPermissionsSmokeTest
| needs its class to be missing.
|
*/

use App\Domain\Role\BulkActions\BulkDeleteRoleAction;
use App\Domain\Role\Queries\RoleFilterOptionsQuery;
use App\Domain\Role\Queries\RoleSelectOptionsQuery;
use App\Domain\User\BulkActions\BulkDeleteUserAction;
use App\Http\Middleware\EnsurePasswordNotExpired;
use App\Http\Resources\Admin\User\UserResource;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Lvntr\StarterKit\Domain\GlobalSearch\KitSearchProviders;
use Lvntr\StarterKit\Domain\User\Actions\ImportUsersAction;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Tests\TestCase;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\QueryBuilder\QueryBuilderServiceProvider;

uses(TestCase::class);

const RAT_OLD = 'First-Pass-41!';
const RAT_NEW = 'Second-Pass-52!';

function ratRoot(): string
{
    return dirname(__DIR__, 3);
}

function ratUser(string $name, ?string $role = null): User
{
    if ($role !== null) {
        $user = User::query()->create(['first_name' => $name, 'last_name' => 'X', 'email' => "{$name}@rat.test", 'password' => RAT_OLD, 'status' => 'active']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->assignRole($role);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return User::query()->where('email', "{$name}@rat.test")->firstOrFail();
}

/** Create or update a user through the admin routes. */
function ratSave(string $as, string $name, string $role, ?string $password = null): TestResponse
{
    $existing = User::query()->where('email', "{$name}@rat.test")->first();

    test()->flushSession();
    app('auth')->forgetGuards();

    return test()->actingAs(ratUser($as), 'web')->json(
        $existing === null ? 'POST' : 'PUT',
        '/users'.($existing === null ? '' : '/'.$existing->getKey()),
        ['first_name' => $name, 'last_name' => 'X', 'email' => "{$name}@rat.test", 'status' => 'active', 'role' => $role]
            + ($password === null ? [] : ['password' => $password, 'password_confirmation' => $password]),
    );
}

beforeEach(function (): void {
    $this->ratLoader = function (string $class): void {
        $file = ratRoot().'/stubs/app/'.str_replace('\\', '/', substr($class, 4)).'.php';

        if (str_starts_with($class, 'App\\') && is_file($file)) {
            require_once $file;
        }
    };
    spl_autoload_register($this->ratLoader);

    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'app.languages' => ['en' => 'English'],
        'auth.providers.users.model' => User::class,
        'cache.default' => 'array',
        'activitylog.enabled' => false,
        'media-library.media_model' => Media::class,
        'permission' => require ratRoot().'/vendor/spatie/laravel-permission/config/permission.php',
        'permission-resources' => require ratRoot().'/stubs/config/permission-resources.php',
    ]);
    config(['permission.models.role' => Role::class, 'permission.models.permission' => Permission::class]);
    app()->forgetInstance(PermissionRegistrar::class);
    app()->register(InertiaServiceProvider::class);
    app()->register(PermissionServiceProvider::class);
    app()->register(QueryBuilderServiceProvider::class);

    foreach ([
        'stubs/database/migrations/0001_01_01_000000_create_users_table.php',
        'stubs/database/migrations/2026_06_11_090000_add_password_changed_at_to_users_table.php',
        'stubs/database/migrations/2026_08_15_100000_add_timezone_to_users_table.php',
        'stubs/database/migrations/2026_03_08_012102_create_permission_tables.php',
        'database/migrations/2026_06_10_000001_add_color_to_roles_table.php',
        'database/migrations/2026_03_08_205445_create_media_table.php',
        'database/migrations/2026_05_02_094121_add_soft_deletes_to_media_table.php',
        'database/migrations/2026_12_23_100000_create_sk_webhook_tables.php',
    ] as $migration) {
        (require ratRoot().'/'.$migration)->up();
    }

    CheckResourcePermission::flushCache();
    app(Kernel::class);

    Route::get('/login', fn () => 'login')->name('login');
    Route::middleware(['web', 'auth', EnsurePasswordNotExpired::class, 'check.permission'])
        ->group(function (): void {
            require ratRoot().'/stubs/routes/web/user-route.php';
            require ratRoot().'/stubs/routes/web/role-route.php';
        });
    Route::getRoutes()->refreshNameLookups();

    // `architect` holds something admin does not; `uploader` does not.
    foreach ([
        'system_admin' => [1, []],
        'admin' => [2, ['users.create', 'users.read', 'users.update', 'users.delete', 'files.create']],
        'user' => [999, []],
        'architect' => [999, ['roles.create']],
        'uploader' => [999, ['files.create']],
    ] as $name => [$rank, $permissions]) {
        Role::query()->create(['name' => $name, 'guard_name' => 'web', 'display_name' => ['en' => $name], 'sort_order' => $rank])
            ->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    }

    ratUser('root', 'system_admin');
    ratUser('manager', 'admin');

    expect(ratUser('manager')->can('roles.create'))->toBeFalse();
});

afterEach(function (): void {
    spl_autoload_unregister($this->ratLoader);
    CheckResourcePermission::flushCache();
});

it('refuses a role that holds more than the actor does', function (): void {
    ratSave('manager', 'second', 'architect', RAT_OLD)->assertUnprocessable()->assertJsonValidationErrors('role');
    ratSave('manager', 'manager', 'architect')->assertUnprocessable()->assertJsonValidationErrors('role');

    expect(User::query()->where('email', 'second@rat.test')->exists())->toBeFalse()
        ->and(ratUser('manager')->getRoleNames()->all())->toBe(['admin']);

    $rule = app(ImportUsersAction::class)->rules(ratUser('manager'))['role'];
    expect(validator(['role' => 'architect'], ['role' => $rule])->passes())->toBeFalse()
        ->and(validator(['role' => 'uploader'], ['role' => $rule])->passes())->toBeTrue();
});

it('refuses to edit a user who holds more than the actor does', function (): void {
    ratUser('holder', 'architect');

    ratSave('manager', 'holder', 'uploader', RAT_NEW)->assertForbidden();

    expect(Hash::check(RAT_OLD, ratUser('holder')->password))->toBeTrue()
        ->and(ratUser('holder')->getRoleNames()->all())->toBe(['architect']);
});

it('keeps equal and weaker roles assignable, and every role for system_admin', function (): void {
    foreach (['admin', 'user', 'uploader'] as $i => $role) {
        ratSave('manager', "n{$i}", $role, RAT_OLD)->assertRedirect()->assertSessionHasNoErrors();
        ratSave('manager', "n{$i}", $role, RAT_NEW)->assertRedirect()->assertSessionHasNoErrors();

        expect(ratUser("n{$i}")->getRoleNames()->all())->toBe([$role])
            ->and(Hash::check(RAT_NEW, ratUser("n{$i}")->password))->toBeTrue();
    }

    ratSave('manager', 'manager', 'admin')->assertRedirect()->assertSessionHasNoErrors();
    ratSave('root', 'byroot', 'architect', RAT_OLD)->assertRedirect()->assertSessionHasNoErrors();
});

it('still names the stronger role in the filter of the user list', function (): void {
    $options = fn (string $query): array => array_column(app($query)->get(ratUser('manager')), 'value');

    expect($options(RoleSelectOptionsQuery::class))->toContain('admin', 'uploader')->not->toContain('architect')
        ->and($options(RoleFilterOptionsQuery::class))->toContain('admin', 'uploader', 'architect')->not->toContain('system_admin');

    ratUser('holder', 'architect');

    $this->actingAs(ratUser('manager'), 'web')->getJson('/users/dt?filter[role]=architect')
        ->assertOk()->assertJsonFragment(['email' => 'holder@rat.test'])->assertJsonMissing(['email' => 'manager@rat.test']);
});

it('tells the users table which rows the actor may save and delete', function (): void {
    ratUser('holder', 'architect');
    ratUser('direct', 'user')->givePermissionTo('roles.create');
    ratUser('weaker', 'uploader');

    $flags = function (string $as): array {
        app('auth')->forgetGuards();

        return $this->actingAs(ratUser($as), 'web')->getJson('/users/dt?columns=email')->assertOk()
            ->collect('data.data')
            ->mapWithKeys(fn (array $row) => [strtok($row['email'], '@') => [$row['can_update'], $row['can_delete']]])
            ->sortKeys()->all();
    };

    Model::preventLazyLoading();

    try {
        expect($flags('manager'))->toBe([
            'direct' => [false, false],
            'holder' => [false, false],
            'manager' => [true, false],
            'weaker' => [true, true],
        ])->and($flags('root'))->toBe([
            'direct' => [true, true],
            'holder' => [true, true],
            'manager' => [true, true],
            'root' => [true, false],
            'weaker' => [true, true],
        ]);
    } finally {
        Model::preventLazyLoading(false);
    }

    // The same resource answers the API: its shape stays as it was.
    $row = ratUser('weaker')->load('roles', 'permissions');
    expect((new UserResource($row))->resolve(Request::create('/api/v1/users')))->not->toHaveKeys(['can_update', 'can_delete']);
});

it('refuses to delete a user who holds more than the actor does, alone or in bulk', function (): void {
    ratUser('holder', 'architect');
    ratUser('direct', 'user')->givePermissionTo('roles.create');
    ratUser('weaker', 'uploader');
    ratUser('peer', 'admin');

    foreach (['holder', 'direct'] as $name) {
        $this->actingAs(ratUser('manager'), 'web')->deleteJson('/users/'.ratUser($name)->getKey())->assertForbidden();
    }

    $ids = User::query()->pluck('id')->all();
    $this->actingAs(ratUser('manager'), 'web')->post('/users/bulk', ['action' => 'delete', 'ids' => $ids])->assertRedirect();

    expect(User::query()->orderBy('email')->pluck('first_name')->all())->toBe(['direct', 'holder', 'manager', 'root']);

    $this->actingAs(ratUser('root'), 'web')->delete('/users/'.ratUser('holder')->getKey())->assertRedirect();
    $this->actingAs(ratUser('root'), 'web')->post('/users/bulk', ['action' => 'delete', 'ids' => $ids])->assertRedirect();

    expect(User::query()->pluck('first_name')->all())->toBe(['root']);
});

it('lets a bulk delete through only for users the single delete accepts', function (): void {
    ratUser('plain', 'user')->syncRoles([]);
    ratUser('roleless', 'user')->syncRoles([])->givePermissionTo('users.delete');
    ratUser('reader', 'user');

    $deletable = fn (string $as): array => (new BulkDeleteUserAction)
        ->authorize(ratUser($as), User::query()->orderBy('email')->get())->pluck('first_name')->all();

    expect($deletable('manager'))->toBe(['plain', 'reader', 'roleless'])
        ->and($deletable('root'))->toBe(['manager', 'plain', 'reader', 'roleless'])
        ->and($deletable('roleless'))->toBe([])
        ->and($deletable('reader'))->toBe([]);
});

it('refuses to delete or rename a role that holds more than the actor does', function (): void {
    ratUser('manager')->givePermissionTo(array_map(
        fn (string $permission) => Permission::findOrCreate($permission, 'web'),
        ['roles.read', 'roles.update', 'roles.delete'],
    ));
    $role = fn (string $name): ?Role => Role::query()->where('name', $name)->first();
    $rename = fn (Role $role, string $name): TestResponse => $this->actingAs(ratUser('manager'), 'web')->putJson("/roles/{$role->id}", [
        'name' => $name, 'display_name' => ['en' => 'New label'], 'color' => 'red', 'permissions' => [],
    ]);

    $this->actingAs(ratUser('manager'), 'web')->deleteJson('/roles/'.$role('architect')->id)->assertForbidden();
    $rename($role('architect'), 'draftsman')->assertUnprocessable()->assertJsonValidationErrors('name');

    // The rest of the role stays editable, and what the actor lacks stays on it.
    $rename($role('architect'), 'architect')->assertRedirect();
    expect($role('architect')->display_name)->toBe(['en' => 'New label'])
        ->and($role('architect')->permissions->pluck('name')->all())->toBe(['roles.create']);

    expect(ratUser('manager')->can('delete', $role('architect')))->toBeFalse()
        ->and(ratUser('manager')->can('delete', $role('uploader')))->toBeTrue()
        ->and((new BulkDeleteRoleAction)->authorize(ratUser('manager'), Role::query()->get())->pluck('name')->all())->toBe(['uploader'])
        ->and((new BulkDeleteRoleAction)->authorize(ratUser('root'), Role::query()->get())->pluck('name')->all())->toBe(['architect', 'uploader']);

    $rename($role('uploader'), 'sender')->assertRedirect();
    $this->actingAs(ratUser('manager'), 'web')->delete('/roles/'.$role('sender')->id)->assertRedirect();
    expect($role('sender'))->toBeNull()->and($role('uploader'))->toBeNull();
});

it('opens the edit page, and links to it, only for a user the actor may save', function (): void {
    ratUser('holder', 'architect');
    ratUser('weaker', 'uploader');

    $edit = fn (string $name): TestResponse => $this->actingAs(ratUser('manager'), 'web')
        ->withHeaders(['X-Inertia' => 'true'])->get('/users/'.ratUser($name)->getKey().'/edit');
    $edit('holder')->assertForbidden();
    expect($edit('weaker')->status())->not->toBe(403);

    $url = fn (string $as, string $name): string => (new ReflectionMethod(KitSearchProviders::class, 'users'))
        ->invoke(null, $name, ratUser($as))[0]['url'];

    expect($url('manager', 'holder'))->toEndWith('/users')
        ->and($url('manager', 'weaker'))->toEndWith('/edit')
        ->and($url('root', 'holder'))->toEndWith('/edit');
});

it('uses web permissions and roles even when the request selects the api guard', function (): void {
    config(['auth.guards.api' => ['driver' => 'session', 'provider' => 'users']]);
    app('auth')->shouldUse('api');

    expect(Role::findByName('admin')->guard_name)->toBe('web')
        ->and(Permission::findByName('users.update')->guard_name)->toBe('web')
        ->and(Role::create(['name' => 'operator'])->guard_name)->toBe('web')
        ->and(Permission::create(['name' => 'reports.read'])->guard_name)->toBe('web');
});
