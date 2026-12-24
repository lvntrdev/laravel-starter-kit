<?php

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lvntr\StarterKit\Domain\DatatableView\Models\DatatableView;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Facades\DatatableViews;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

/*
|--------------------------------------------------------------------------
| Saved table views — whose they are, and who may change them
|--------------------------------------------------------------------------
|
| The real routes over the real migration, with the shipped App\Models\User on
| a UUID-keyed `users` table.
|
| SQLite ignores row locks and has foreign keys off inside the test's
| transaction, so neither the locking nor the cascades are covered here.
|
*/

if (! enum_exists(RoleEnum::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Enums/RoleEnum.php';
}

if (! class_exists(User::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/User.php';
}

const DTV_TABLES = ['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions', 'users'];

const DTV_VIEW = [
    'search' => 'ada',
    'sortKey' => 'email',
    'sortOrder' => 'desc',
    'perPage' => 25,
    'filters' => ['status' => 'active', 'user.name' => 'x', 'created_at' => ['2026-01-01', null], 'level' => 3, 'on' => true, 'none' => null],
    'order' => ['email', 'status'],
    'hidden' => ['status'],
];

/** Called without a body, which is invalid wherever one is read. */
const DTV_ENDPOINTS = [
    'list' => ['GET', ''],
    'save' => ['POST', ''],
    'default' => ['PUT', '/default'],
    'share' => ['PATCH', '/1'],
    'remove' => ['DELETE', '/1'],
];

function dtvMigration(): object
{
    return require dirname(__DIR__, 3).'/database/migrations/2026_12_24_100000_create_sk_datatable_view_tables.php';
}

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'permission.teams' => false,
        'auth.providers.users.model' => User::class,
    ]);

    foreach (DTV_TABLES as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('first_name');
        $table->string('last_name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->rememberToken();
        $table->string('status')->default('active');
        $table->timestamp('password_changed_at')->nullable();
        $table->string('timezone', 64)->nullable();
        $table->softDeletes();
        $table->timestamps();
    });

    foreach (['permissions', 'roles'] as $name) {
        Schema::create($name, function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            // Eloquent caches a model's column list for the whole process.
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    foreach (['model_has_permissions' => 'permission_id', 'model_has_roles' => 'role_id'] as $name => $key) {
        Schema::create($name, function (Blueprint $table) use ($key): void {
            $table->unsignedBigInteger($key);
            $table->string('model_type');
            $table->uuid('model_id');
        });
    }

    Schema::create('role_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('permission_id');
        $table->unsignedBigInteger('role_id');
    });

    dtvMigration()->up();

    app()->register(PermissionServiceProvider::class);
    ApiExceptionHandler::register(new Exceptions(app(ExceptionHandler::class)));

    DatatableViews::register('dtv-items', 'dtv.read');
    DatatableViews::register('dtv-other', 'dtv.read');

    foreach (['dtv.read', 'saved-views.share'] as $permission) {
        Permission::create(['name' => $permission, 'guard_name' => 'web']);
    }

    Role::create(['name' => 'system_admin', 'guard_name' => 'web']);
});

/** @param  list<string>  $permissions */
function dtvUser(array $permissions = ['dtv.read'], ?string $role = null): User
{
    $user = User::withoutEvents(fn (): User => User::query()->create([
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => Str::random(12).'@example.test', 'password' => 'x', 'status' => 'active',
    ]));
    $user->forceFill(['email_verified_at' => now(), 'password_changed_at' => now()])->saveQuietly();

    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    if ($role !== null) {
        $user->assignRole($role);
    }

    return $user->refresh();
}

/** A user who may also share. */
function dtvSharer(): User
{
    return dtvUser(['dtv.read', 'saved-views.share']);
}

function dtvStored(User $owner, string $name = 'Mine', bool $shared = false, string $key = 'dtv-items'): DatatableView
{
    return DatatableView::query()->create([
        'user_id' => $owner->getKey(),
        'table_key' => $key,
        'name' => $name,
        'name_hash' => DatatableView::hashName($name),
        'payload' => DTV_VIEW,
        'is_shared' => $shared,
    ]);
}

function dtvDefault(User $user, DatatableView $view): void
{
    DB::table('sk_datatable_view_defaults')->insert([
        'user_id' => $user->getKey(), 'table_key' => $view->table_key, 'view_id' => $view->id,
    ]);
}

/** @param  array<string, mixed>  $body */
function dtvCall(User $user, string $method, string $path = '', array $body = [], string $key = 'dtv-items'): TestResponse
{
    return test()->actingAs($user)->json($method, "/datatable-views/{$key}{$path}", $body);
}

/** @param  array<string, mixed>  $view */
function dtvSave(User $user, string $name = 'Mine', array $view = []): TestResponse
{
    return dtvCall($user, 'POST', '', ['name' => $name, 'view' => [...DTV_VIEW, ...$view]]);
}

/** @return list<int> */
function dtvIds(TestResponse $response): array
{
    return array_column($response->assertOk()->json('data.views'), 'id');
}

/** Everything stored, to prove that a refused request changed nothing. */
function dtvSnapshot(): array
{
    return [
        DB::table('sk_datatable_views')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        DB::table('sk_datatable_view_defaults')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
    ];
}

// ──────────────────────────────────────────────────────────────────────────────
// The table's own gate, on every endpoint and before any other input is read
// ──────────────────────────────────────────────────────────────────────────────

it('refuses a guest', function (string $method, string $path): void {
    $this->json($method, "/datatable-views/dtv-items{$path}")->assertUnauthorized();
})->with(DTV_ENDPOINTS);

it('answers 404 for a table that is not registered', function (string $method, string $path): void {
    dtvCall(dtvSharer(), $method, $path, key: 'nope')->assertNotFound();
})->with(DTV_ENDPOINTS);

it('refuses a user without the permission of the table, even its owner', function (string $method, string $path): void {
    $user = dtvUser(['saved-views.share']);
    expect(dtvStored($user, shared: true)->id)->toBe(1);
    $before = dtvSnapshot();

    dtvCall($user, $method, $path)->assertForbidden();

    expect(dtvSnapshot())->toBe($before);
})->with(DTV_ENDPOINTS);

it('registers the users table and refuses a bad key or an empty permission', function (): void {
    expect(DatatableViews::get('users'))->toBe(['permission' => 'users.read'])
        ->and(fn () => DatatableViews::register('a/b', 'x.read'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DatatableViews::register('orders', ' '))->toThrow(InvalidArgumentException::class)
        // One table in SQL under a case-insensitive collation, two permissions here.
        ->and(fn () => DatatableViews::register('Users', 'x.read'))->toThrow(InvalidArgumentException::class)
        ->and(DatatableViews::get('Users'))->toBeNull();

    DatatableViews::forget('dtv-items');

    expect(DatatableViews::get('dtv-items'))->toBeNull();
});

// ──────────────────────────────────────────────────────────────────────────────
// Saving
// ──────────────────────────────────────────────────────────────────────────────

it('stores a view and answers with the whole list', function (): void {
    $user = dtvUser();

    $response = dtvSave($user, '  Mine ', ['unknown' => 'dropped'])->assertOk();
    $view = DatatableView::query()->sole();

    expect($response->json('data'))->toEqual([
        'can_share' => false,
        'default_id' => null,
        'views' => [[
            'id' => $view->id, 'name' => 'Mine', 'is_shared' => false, 'is_own' => true, 'can_delete' => true, 'view' => DTV_VIEW,
        ]],
    ])
        ->and($view->user_id)->toBe($user->getKey())
        ->and(array_keys($view->payload))->toBe(array_keys(DTV_VIEW))
        ->and(dtvCall($user, 'GET')->json('data'))->toEqual($response->json('data'));
});

it('sends empty filters as an object', function (): void {
    $content = dtvSave(dtvUser(), view: ['filters' => [], 'search' => null, 'sortKey' => null, 'order' => [], 'hidden' => []])
        ->assertOk()->getContent();

    expect($content)->toContain('"filters":{}')->toContain('"order":[]')->toContain('"search":null');
});

it('treats names that differ only in case or surrounding spaces as one view', function (): void {
    $user = dtvUser();
    dtvSave($user, 'Çalışan ÖZETİ')->assertOk();
    $id = DatatableView::query()->sole()->id;

    dtvSave($user, '  çalışan ÖZETİ ', ['perPage' => 100])->assertOk();

    $view = DatatableView::query()->sole();
    expect($view->id)->toBe($id)
        ->and($view->name)->toBe('çalışan ÖZETİ')
        ->and($view->payload['perPage'])->toBe(100);
});

it('keeps the same name apart for another user and another table', function (): void {
    [$ada, $eve] = [dtvUser(), dtvUser()];
    $kept = [dtvStored($eve, shared: true)->id, dtvStored($ada, key: 'dtv-other')->id];

    dtvSave($ada, view: ['perPage' => 100])->assertOk();

    expect(DatatableView::query()->count())->toBe(3)
        ->and(DatatableView::query()->findMany($kept)->pluck('payload.perPage')->all())->toBe([25, 25]);
});

it('caps the own views of a table at 50, but still replaces one', function (): void {
    $user = dtvUser();

    foreach (range(1, 49) as $i) {
        dtvStored($user, "View {$i}");
    }
    dtvStored($user, 'Elsewhere', key: 'dtv-other');
    dtvStored(dtvUser(), 'Not mine', shared: true);

    dtvSave($user, 'View 50')->assertOk();
    dtvSave($user, 'View 51')->assertStatus(422);
    dtvSave($user, 'view 50', ['perPage' => 100])->assertOk();

    expect(DatatableView::query()->where('user_id', $user->getKey())->where('table_key', 'dtv-items')->count())->toBe(50);
});

it('refuses what exceeds a limit', function (array $view, string $error): void {
    dtvSave(dtvUser(), view: $view)->assertStatus(422)->assertJsonValidationErrors($error);

    expect(DatatableView::query()->count())->toBe(0);
})->with([
    'search too long' => [['search' => str_repeat('a', 256)], 'view.search'],
    'search not text' => [['search' => ['a']], 'view.search'],
    'sortKey too long' => [['sortKey' => str_repeat('a', 101)], 'view.sortKey'],
    'sortOrder unknown' => [['sortOrder' => 'up'], 'view.sortOrder'],
    'perPage zero' => [['perPage' => 0], 'view.perPage'],
    'perPage above 500' => [['perPage' => 501], 'view.perPage'],
    'perPage not whole' => [['perPage' => 1.5], 'view.perPage'],
    '51 filters' => [['filters' => array_fill_keys(array_map(fn (int $i): string => "f{$i}", range(1, 51)), 1)], 'view.filters'],
    'filters missing' => [['filters' => null], 'view.filters'],
    'filter text too long' => [['filters' => ['a' => str_repeat('a', 256)]], 'view.filters'],
    'filter list of three' => [['filters' => ['a' => ['x', 'y', 'z']]], 'view.filters'],
    'filter list of numbers' => [['filters' => ['a' => [1, 2]]], 'view.filters'],
    'filter list text too long' => [['filters' => ['a' => [str_repeat('a', 256)]]], 'view.filters'],
    'filter keyed list' => [['filters' => ['a' => ['x' => 'y']]], 'view.filters'],
    'filter nested' => [['filters' => ['a.b' => [['x']]]], 'view.filters'],
    '201 columns' => [['order' => array_fill(0, 201, 'a')], 'view.order'],
    'column too long' => [['hidden' => [str_repeat('a', 101)]], 'view.hidden'],
    'column not text' => [['hidden' => [1]], 'view.hidden'],
    'order keyed' => [['order' => ['a' => 'b']], 'view.order'],
    'more than 16 KB' => [['order' => array_fill(0, 200, str_repeat('a', 90))], 'view'],
]);

it('accepts each limit itself', function (array $view): void {
    dtvSave(dtvUser(), str_repeat('ş', 60), $view)->assertOk();
})->with([
    'texts' => [['search' => str_repeat('ş', 255), 'sortKey' => str_repeat('a', 100), 'perPage' => 500]],
    'filters' => [['filters' => array_fill_keys(array_map(fn (int $i): string => "f{$i}", range(1, 50)), str_repeat('a', 255))]],
    'columns' => [['order' => array_fill(0, 200, 'a'), 'hidden' => [str_repeat('a', 100)]]],
]);

it('refuses a name that is missing, blank, too long or not text', function (mixed $name): void {
    dtvCall(dtvUser(), 'POST', '', ['name' => $name, 'view' => DTV_VIEW])->assertStatus(422)->assertJsonValidationErrors('name');
})->with([[null], ['   '], [str_repeat('a', 61)], [['a']]]);

it('refuses text that is not UTF-8 instead of failing', function (array $body, string $error): void {
    $this->actingAs(dtvUser())
        ->post('/datatable-views/dtv-items', array_replace_recursive(['name' => 'Mine', 'view' => ['sortOrder' => 'asc', 'perPage' => 10, 'filters' => ['a' => 'b'], 'order' => ['a'], 'hidden' => ['a']]], $body), ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors($error);
})->with([
    'name' => [['name' => "a\xB1"], 'name'],
    'search' => [['view' => ['search' => "a\xB1"]], 'view'],
]);

// ──────────────────────────────────────────────────────────────────────────────
// Another user's private view
// ──────────────────────────────────────────────────────────────────────────────

it('keeps a private view out of the list and answers 404 for it', function (string $method, string $path, array $body): void {
    $view = dtvStored(dtvUser());
    // Every power but ownership.
    $other = dtvUser(['dtv.read', 'saved-views.share'], 'system_admin');
    $before = dtvSnapshot();

    expect(dtvIds(dtvCall($other, 'GET')))->toBe([]);

    $body = array_map(fn (mixed $value): mixed => $value === ':id' ? $view->id : $value, $body);
    $private = dtvCall($other, $method, str_replace(':id', (string) $view->id, $path), $body)->assertNotFound();
    $missing = dtvCall($other, $method, str_replace(':id', '999', $path), array_map(fn (mixed $value): mixed => $value === $view->id ? 999 : $value, $body))->assertNotFound();

    // Same answer as for an id that does not exist.
    expect(Arr::except($private->json(), 'trace_id'))->toBe(Arr::except($missing->json(), 'trace_id'))
        ->and(dtvSnapshot())->toBe($before);
})->with([
    'share' => ['PATCH', '/:id', ['is_shared' => true]],
    'unshare' => ['PATCH', '/:id', ['is_shared' => false]],
    'default' => ['PUT', '/default', ['view_id' => ':id']],
    'remove' => ['DELETE', '/:id', []],
]);

it('answers 404 for a private view to a user who could not share it either', function (): void {
    $view = dtvStored(dtvUser());

    dtvCall(dtvUser(), 'PATCH', "/{$view->id}", ['is_shared' => true])->assertNotFound();
});

it('does not reach a view through the key of another table', function (string $method, string $path, array $body): void {
    $user = dtvSharer();
    $view = dtvStored($user, shared: true, key: 'dtv-other');
    $before = dtvSnapshot();

    dtvCall($user, $method, str_replace(':id', (string) $view->id, $path), array_map(fn (mixed $value): mixed => $value === ':id' ? $view->id : $value, $body))
        ->assertNotFound();

    expect(dtvSnapshot())->toBe($before)
        ->and(dtvIds(dtvCall($user, 'GET')))->toBe([]);
})->with([
    'share' => ['PATCH', '/:id', ['is_shared' => false]],
    'default' => ['PUT', '/default', ['view_id' => ':id']],
    'remove' => ['DELETE', '/:id', []],
]);

it('answers 404 for an id that no database could hold', function (): void {
    dtvCall(dtvUser(), 'DELETE', '/99999999999999999999999')->assertNotFound();
    dtvCall(dtvUser(), 'DELETE', '/abc')->assertNotFound();
});

// ──────────────────────────────────────────────────────────────────────────────
// Sharing
// ──────────────────────────────────────────────────────────────────────────────

it('lists a shared view to others, who may use it but not change it', function (): void {
    $owner = dtvSharer();
    $view = dtvStored($owner, 'Team');
    $other = dtvSharer();

    expect(dtvCall($owner, 'PATCH', "/{$view->id}", ['is_shared' => true])->assertOk()->json('data.views.0.is_shared'))->toBeTrue()
        ->and(dtvCall($other, 'GET')->json('data.views.0'))->toMatchArray([
            'id' => $view->id, 'is_shared' => true, 'is_own' => false, 'can_delete' => false,
        ])
        ->and(dtvCall($other, 'PUT', '/default', ['view_id' => $view->id])->assertOk()->json('data.default_id'))->toBe($view->id);

    $before = dtvSnapshot();
    dtvCall($other, 'PATCH', "/{$view->id}", ['is_shared' => false])->assertForbidden();
    dtvCall($other, 'DELETE', "/{$view->id}")->assertForbidden();
    expect(dtvSnapshot())->toBe($before);
});

it('needs the permission to share, but not to stop sharing', function (): void {
    $user = dtvUser();
    $private = dtvStored($user, 'Private');
    $shared = dtvStored($user, 'Shared', shared: true);

    expect(dtvCall($user, 'GET')->json('data.can_share'))->toBeFalse();
    dtvCall($user, 'PATCH', "/{$private->id}", ['is_shared' => true])->assertForbidden();
    dtvCall($user, 'PATCH', "/{$shared->id}", ['is_shared' => false])->assertOk();

    expect($private->refresh()->is_shared)->toBeFalse()
        ->and($shared->refresh()->is_shared)->toBeFalse();
});

it('needs the permission to replace an own shared view, and keeps it shared', function (): void {
    $user = dtvUser();
    $view = dtvStored($user, 'Team', shared: true);
    $before = dtvSnapshot();

    dtvSave($user, 'team', ['perPage' => 100])->assertForbidden();
    expect(dtvSnapshot())->toBe($before);

    $user->givePermissionTo('saved-views.share');
    dtvSave($user->refresh(), 'team', ['perPage' => 100])->assertOk();

    expect($view->refresh()->is_shared)->toBeTrue()
        ->and($view->payload['perPage'])->toBe(100);
});

it('clears the defaults of others when a view is no longer shared, not the one of its owner', function (): void {
    [$owner, $other] = [dtvSharer(), dtvUser()];
    $view = dtvStored($owner, 'Team', shared: true);
    $unrelated = dtvStored($other, 'Own', key: 'dtv-other');
    dtvDefault($owner, $view);
    dtvDefault($other, $view);
    dtvDefault($other, $unrelated);

    expect(dtvCall($owner, 'PATCH', "/{$view->id}", ['is_shared' => false])->assertOk()->json('data.default_id'))->toBe($view->id)
        ->and(DB::table('sk_datatable_view_defaults')->orderBy('id')->pluck('view_id', 'user_id')->all())
        ->toBe([$owner->getKey() => $view->id, $other->getKey() => $unrelated->id]);
});

it('needs is_shared to be given', function (): void {
    $user = dtvSharer();
    $view = dtvStored($user);

    dtvCall($user, 'PATCH', "/{$view->id}")->assertStatus(422)->assertJsonValidationErrors('is_shared');
});

it('closes only the share route while impersonating', function (): void {
    // The middleware itself runs in ImpersonationSecurityTest.
    $blocked = array_filter(
        array_keys(Route::getRoutes()->getRoutesByName()),
        fn (string $name): bool => str_starts_with($name, 'datatable-views.') && Str::is(PreventDuringImpersonation::BLOCKED_ROUTES, $name),
    );

    expect(array_values($blocked))->toBe(['datatable-views.share']);
});

it('leaves a shared view as it is while impersonating, but not a private one', function (): void {
    $user = dtvSharer();
    $shared = dtvStored($user, 'Team', shared: true);
    $private = dtvStored($user, 'Mine');
    $before = dtvSnapshot();
    test()->withSession([ImpersonationSession::IMPERSONATOR_ID => dtvUser([], 'system_admin')->getKey()]);

    $list = dtvCall($user, 'GET')->assertOk();
    expect($list->json('data.can_share'))->toBeFalse()
        ->and(array_column($list->json('data.views'), 'can_delete', 'name'))->toBe(['Mine' => true, 'Team' => false]);

    dtvSave($user, 'team', ['perPage' => 100])->assertForbidden();
    dtvCall($user, 'DELETE', "/{$shared->id}")->assertForbidden();
    expect(dtvSnapshot())->toBe($before);

    dtvSave($user, 'Mine', ['perPage' => 100])->assertOk();
    dtvCall($user, 'DELETE', "/{$private->id}")->assertOk();
});

// ──────────────────────────────────────────────────────────────────────────────
// Removing and the default
// ──────────────────────────────────────────────────────────────────────────────

it('lets the owner remove a view', function (bool $shared): void {
    $user = dtvUser();
    $view = dtvStored($user, shared: $shared);

    expect(dtvIds(dtvCall($user, 'DELETE', "/{$view->id}")))->toBe([])
        ->and(DatatableView::query()->count())->toBe(0);
})->with(['private' => [false], 'shared' => [true]]);

it('lets system_admin remove a shared view of someone else, but not take it over', function (): void {
    $view = dtvStored(dtvUser(), 'Team', shared: true);
    $admin = dtvUser(['dtv.read', 'saved-views.share'], 'system_admin');

    expect(dtvCall($admin, 'GET')->json('data.views.0'))->toMatchArray(['is_own' => false, 'can_delete' => true]);
    dtvCall($admin, 'PATCH', "/{$view->id}", ['is_shared' => false])->assertForbidden();

    expect(dtvIds(dtvCall($admin, 'DELETE', "/{$view->id}")))->toBe([]);
});

it('sets, replaces and clears one default per table', function (): void {
    $user = dtvUser();
    [$first, $second] = [dtvStored($user, 'A'), dtvStored($user, 'B')];
    $elsewhere = dtvStored($user, 'C', key: 'dtv-other');
    dtvDefault($user, $elsewhere);

    expect(dtvCall($user, 'PUT', '/default', ['view_id' => $first->id])->json('data.default_id'))->toBe($first->id)
        ->and(dtvCall($user, 'PUT', '/default', ['view_id' => $second->id])->json('data.default_id'))->toBe($second->id)
        ->and(DB::table('sk_datatable_view_defaults')->count())->toBe(2)
        ->and(dtvCall($user, 'PUT', '/default', ['view_id' => null])->assertOk()->json('data.default_id'))->toBeNull()
        ->and(DB::table('sk_datatable_view_defaults')->pluck('view_id')->all())->toBe([$elsewhere->id]);

    dtvCall($user, 'PUT', '/default')->assertStatus(422)->assertJsonValidationErrors('view_id');
    dtvCall($user, 'PUT', '/default', ['view_id' => 'abc'])->assertStatus(422);
});

it('sorts by name without regard to case, own and shared together', function (): void {
    $user = dtvUser();
    dtvStored($user, 'beta');
    dtvStored(dtvUser(), 'Alpha', shared: true);
    dtvStored($user, 'Gamma');
    dtvStored(dtvUser(), 'Hidden');

    expect(array_column(dtvCall($user, 'GET')->json('data.views'), 'name'))->toBe(['Alpha', 'beta', 'Gamma']);
});

it('drops both tables on rollback', function (): void {
    dtvMigration()->down();

    expect(Schema::hasTable('sk_datatable_views'))->toBeFalse()
        ->and(Schema::hasTable('sk_datatable_view_defaults'))->toBeFalse();
});
