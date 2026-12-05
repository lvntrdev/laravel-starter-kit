<?php

/*
|--------------------------------------------------------------------------
| Users CSV export — permission gate + role-hierarchy visibility
|--------------------------------------------------------------------------
|
| Invariant: GET users/export (route `users.export`) is gated by the
| `users.export` permission, and the file never contains a user the role
| hierarchy hides from the actor in the table.
|
| The shipped UserDatatableQuery::export() cannot be called from this suite.
| It takes an App\Models\User and its scope reads App\Enums\RoleEnum; once
| both are loaded, StarterKitServiceProvider::configureGates() registers a
| User-typed Gate::before for every later test in the process (see the
| BulkDeleteRoleActionTest header). So the guarantee is covered from two sides:
|
|   1. Behaviour — the package DatatableQueryBuilder::export() over a query
|      narrowed by UserDatatableQuery::scopeByHierarchy() (the WHERE core of
|      applyVisibilityScope()), on a local model with the real Spatie roles
|      relation and a sort_order column.
|   2. Source contract — export() and response() both go through builder(),
|      and builder() is the only place that builds the users query, always
|      through applyVisibilityScope(). Without (2), (1) says nothing about
|      the shipped endpoint.
|
| Gate cases call CheckResourcePermission::handle() directly with a named
| Route (the CheckResourcePermissionTest pattern). This directory is bound to
| DatabaseTestCase, so the Spatie provider and tables are set up inline here.
|
*/

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Domain\User\Queries\UserDatatableQuery;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Permission\Traits\HasRoles;
use Spatie\QueryBuilder\QueryBuilderRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserExportTestUser extends AuthUser
{
    use HasRoles;

    protected $table = 'users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

beforeEach(function (): void {
    config()->set('permission.teams', false);
    config()->set('app.display_timezone', 'UTC');

    foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions', 'activity_log'] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('permissions', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
        $table->unique(['name', 'guard_name']);
    });

    // sort_order: the kit's roles table carries it; the hierarchy scope reads it.
    Schema::create('roles', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->integer('sort_order')->default(0);
        $table->timestamps();
        $table->unique(['name', 'guard_name']);
    });

    Schema::create('model_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('permission_id');
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
        $table->primary(['permission_id', 'model_id', 'model_type']);
    });

    Schema::create('model_has_roles', function (Blueprint $table): void {
        $table->unsignedBigInteger('role_id');
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
        $table->primary(['role_id', 'model_id', 'model_type']);
    });

    Schema::create('role_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('permission_id');
        $table->unsignedBigInteger('role_id');
        $table->primary(['permission_id', 'role_id']);
    });

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable()->index();
        $table->text('description');
        $table->nullableMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer', 'causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });

    // Runtime registration: Gate is already resolved, so Spatie's
    // callAfterResolving() hooks its Gate::before (can() → checkPermissionTo) now.
    app()->register(PermissionServiceProvider::class);

    CheckResourcePermission::flushCache();
});

afterEach(function (): void {
    foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions', 'activity_log'] as $table) {
        Schema::dropIfExists($table);
    }
});

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

/** @param  string[]  $permissions */
function uexUser(string $email, ?string $role = null, array $permissions = []): UserExportTestUser
{
    $user = UserExportTestUser::query()->create([
        'name' => $email,
        'email' => $email,
        'password' => 'x',
    ]);

    if ($role !== null) {
        $user->assignRole($role);
    }

    foreach ($permissions as $permission) {
        $user->givePermissionTo($permission);
    }

    return $user;
}

/** Runs the permission middleware against a route carrying $routeName. */
function uexGate(string $routeName, ?UserExportTestUser $user): Response
{
    $request = Request::create('/users/export', 'GET');
    $route = new Route(['GET'], '/users/export', ['as' => $routeName]);
    $request->setRouteResolver(fn () => $route);
    $request->setUserResolver(fn () => $user);

    return (new CheckResourcePermission)->handle($request, fn (): Response => new Response('ok', 200));
}

/** Swap in a GET request so Spatie (query bag) and request() both see the params. */
function uexRequest(array $query = []): void
{
    app()->instance('request', Request::create('/users/export', 'GET', $query));
    app()->bind(
        QueryBuilderRequest::class,
        fn (): QueryBuilderRequest => QueryBuilderRequest::fromRequest(request()),
    );
}

/**
 * The users table as the actor may see it: the shipped hierarchy WHERE core,
 * fed exactly the inputs applyVisibilityScope() derives from the actor.
 */
function uexTable(UserExportTestUser $actor): DatatableQueryBuilder
{
    $min = $actor->roles->min('sort_order');

    $scoped = UserDatatableQuery::scopeByHierarchy(
        UserExportTestUser::query(),
        $actor->hasRole('system_admin'),
        $min === null ? null : (int) $min,
    );

    return DatatableQueryBuilder::for($scoped)
        ->searchable(['id', 'first_name', 'last_name', 'email'])
        ->sortable(['id', 'email', 'created_at'])
        ->columns(['email', 'name'])
        ->filterable(['email'])
        ->with(['roles'])
        ->defaultSort('-created_at');
}

/** @return array{body: string, emails: list<string>} */
function uexExport(UserExportTestUser $actor, array $query = []): array
{
    test()->actingAs($actor);
    uexRequest($query);

    $response = uexTable($actor)->export('users');

    expect($response)->toBeInstanceOf(StreamedResponse::class);

    ob_start();
    $response->sendContent();
    $body = (string) ob_get_clean();

    $lines = array_values(array_filter(
        explode("\n", (string) preg_replace('/^\xEF\xBB\xBF/', '', $body)),
        fn (string $line): bool => $line !== '',
    ));
    array_shift($lines); // header row

    // Column 0 is the prepended id, column 1 is `email`.
    $emails = array_map(fn (string $line): string => str_getcsv($line, ',', '"', '')[1], $lines);
    sort($emails);

    return ['body' => $body, 'emails' => $emails];
}

/** system_admin (1) > admin (5) > user (10); plus one role-less user. */
function uexHierarchy(): void
{
    Role::create(['name' => 'system_admin', 'guard_name' => 'web', 'sort_order' => 1]);
    Role::create(['name' => 'admin', 'guard_name' => 'web', 'sort_order' => 5]);
    Role::create(['name' => 'user', 'guard_name' => 'web', 'sort_order' => 10]);

    uexUser('root@x.test', 'system_admin');
    uexUser('admin@x.test', 'admin');
    uexUser('member@x.test', 'user');
    uexUser('roleless@x.test');
}

function uexMethodSource(string $method): string
{
    $ref = new ReflectionMethod(UserDatatableQuery::class, $method);
    $lines = file((string) $ref->getFileName());

    return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
}

// ──────────────────────────────────────────────────────────────────────────────
// Gate — users.export
// ──────────────────────────────────────────────────────────────────────────────

it('resolves the shipped route name (and an admin.-prefixed one) to users.export', function (): void {
    foreach (['users.export', 'admin.users.export'] as $name) {
        expect(CheckResourcePermission::resolutionFor(new Route(['GET'], '/users/export', ['as' => $name])))
            ->toBe('users.export');
    }
});

it('denies a user who can read the table but holds no users.export', function (): void {
    Permission::findOrCreate('users.read');
    Permission::findOrCreate('users.export');

    $reader = uexUser('reader@x.test', permissions: ['users.read']);

    expect($reader->can('users.read'))->toBeTrue();

    foreach (['users.export', 'admin.users.export'] as $name) {
        expect(fn () => uexGate($name, $reader))->toThrow(AuthorizationException::class);
        expect(fn () => uexGate($name, null))->toThrow(AuthorizationException::class);
    }
});

it('lets a user holding users.export through the gate (positive control)', function (): void {
    Permission::findOrCreate('users.export');

    $exporter = uexUser('exporter@x.test', permissions: ['users.export']);

    expect(uexGate('users.export', $exporter)->getStatusCode())->toBe(200);
});

it('denies an unseeded users.export in production, even with allow_unmapped', function (): void {
    Permission::findOrCreate('users.read');
    $reader = uexUser('reader@x.test', permissions: ['users.read']);

    app()->detectEnvironment(fn () => 'production');

    expect(fn () => uexGate('users.export', $reader))->toThrow(AuthorizationException::class);

    config()->set('starter-kit.permissions.allow_unmapped', true);

    expect(fn () => uexGate('users.export', $reader))->toThrow(AuthorizationException::class);
});

// ──────────────────────────────────────────────────────────────────────────────
// Data — the file never holds a user the hierarchy hides
// ──────────────────────────────────────────────────────────────────────────────

it('exports every user for a system_admin actor', function (): void {
    uexHierarchy();

    $export = uexExport(UserExportTestUser::query()->where('email', 'root@x.test')->firstOrFail());

    expect($export['emails'])->toBe(['admin@x.test', 'member@x.test', 'roleless@x.test', 'root@x.test']);
});

it('never exports a user ranked above a non-system_admin actor', function (): void {
    uexHierarchy();

    $admin = UserExportTestUser::query()->where('email', 'admin@x.test')->firstOrFail();
    $export = uexExport($admin);

    expect($export['emails'])->toBe(['admin@x.test', 'member@x.test', 'roleless@x.test'])
        ->and($export['body'])->not->toContain('root@x.test');

    $member = UserExportTestUser::query()->where('email', 'member@x.test')->firstOrFail();
    $export = uexExport($member);

    expect($export['emails'])->toBe(['member@x.test', 'roleless@x.test'])
        ->and($export['body'])->not->toContain('root@x.test')
        ->and($export['body'])->not->toContain('admin@x.test');
});

it('limits a role-less actor to other role-less users', function (): void {
    uexHierarchy();

    $export = uexExport(UserExportTestUser::query()->where('email', 'roleless@x.test')->firstOrFail());

    expect($export['emails'])->toBe(['roleless@x.test']);
});

it('cannot reach a hidden user through search or a filter', function (): void {
    uexHierarchy();

    $member = UserExportTestUser::query()->where('email', 'member@x.test')->firstOrFail();

    foreach ([['filter' => ['search' => 'root@x.test']], ['filter' => ['email' => 'admin@x.test']]] as $query) {
        $export = uexExport($member, $query);

        expect($export['emails'])->toBe([])
            ->and($export['body'])->not->toContain('root@x.test')
            ->and($export['body'])->not->toContain('admin@x.test');
    }
});

it('rejects an unknown filter or sort with the same exception response() throws, before any audit write', function (array $query): void {
    uexHierarchy();

    $root = UserExportTestUser::query()->where('email', 'root@x.test')->firstOrFail();
    test()->actingAs($root);
    uexRequest($query);

    $fromResponse = null;
    try {
        uexTable($root)->response();
    } catch (Throwable $e) {
        $fromResponse = $e;
    }

    $fromExport = null;
    try {
        uexTable($root)->export('users');
    } catch (Throwable $e) {
        $fromExport = $e;
    }

    expect($fromResponse)->not->toBeNull()
        ->and($fromExport)->not->toBeNull()
        ->and($fromExport::class)->toBe($fromResponse::class)
        ->and(DB::table('activity_log')->count())->toBe(0);
})->with([
    'unknown filter' => [['filter' => ['foo' => 'x']]],
    'unknown sort' => [['sort' => 'password']],
]);

// ──────────────────────────────────────────────────────────────────────────────
// Source contract — the shipped endpoint takes the scoped path
// ──────────────────────────────────────────────────────────────────────────────

it('routes export() and response() through the one scoped builder()', function (): void {
    expect(uexMethodSource('export'))->toContain("return \$this->builder(\$currentUser)->export('users');")
        ->and(uexMethodSource('response'))->toContain('return $this->builder($currentUser)->response();')
        ->and(uexMethodSource('builder'))->toContain('self::applyVisibilityScope(User::query(), $currentUser)');

    // No second, unscoped users query or table chain anywhere in the class
    // (code only — comments may mention either call).
    $file = implode('', array_map(
        fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
        token_get_all((string) file_get_contents((string) (new ReflectionClass(UserDatatableQuery::class))->getFileName())),
    ));
    expect(substr_count($file, 'User::query()'))->toBe(1)
        ->and(substr_count($file, 'DatatableQueryBuilder::for('))->toBe(1);

    // for() returns `new self`: an App\-shim return type would TypeError in every app.
    $type = (new ReflectionMethod(UserDatatableQuery::class, 'builder'))->getReturnType();
    expect($type)->toBeInstanceOf(ReflectionNamedType::class)
        ->and($type->getName())->toBe(DatatableQueryBuilder::class);
});

it('ships a controller action and route that use the scoped query', function (): void {
    $root = dirname(__DIR__, 3);

    $controller = (string) file_get_contents($root.'/stubs/app/Http/Controllers/Admin/UserController.php');
    expect($controller)->toMatch('/public function export\(UserDatatableQuery \$query\): StreamedResponse\s*\{\s*return \$query->export\(Auth::user\(\)\);\s*\}/');

    $routes = (string) file_get_contents($root.'/stubs/routes/web/user-route.php');
    $group = strpos($routes, "->name('users.')");
    $export = strpos($routes, "Route::get('export', 'export')->name('export');");
    $resource = strpos($routes, "Route::resource('users'");

    expect($group)->not->toBeFalse()
        ->and($export)->not->toBeFalse()
        ->and($resource)->not->toBeFalse()
        ->and($export > $group && $export < $resource)->toBeTrue();
});
