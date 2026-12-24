<?php

use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Lvntr\StarterKit\Domain\DatatableImport\BaseCsvImportAction;
use Lvntr\StarterKit\Domain\User\Actions\ImportUsersAction;
use Lvntr\StarterKit\Domain\User\Events\UserCreated;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Facades\DatatableImports;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Permission\Traits\HasRoles;

/*
|--------------------------------------------------------------------------
| CSV import — permission boundary and "all rows or none"
|--------------------------------------------------------------------------
|
| Endpoints and data run over a local import (`dtimp-items`). Its rules hold
| no `unique:`, so a duplicate reaches the database constraint.
|
| The kit's `users` import runs for real, but App\Models\User is never loaded
| (see UserExportTest). The create action and the role query are replaced in
| the container under their App\ names. The bound role query proves that the
| import honours whatever the query returns, NOT the hierarchy itself: the
| shipped RoleSelectOptionsQuery::get() is typed to App\Models\User and cannot
| be called here, so the hierarchy is pinned as a source contract.
|
*/

class DtImpActor extends Authenticatable
{
    use HasRoles;

    protected $table = 'dtimp_users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

class DtImpItemsAction extends BaseCsvImportAction
{
    public static bool $allowed = true;

    public static ?Closure $afterCommit = null;

    public function authorize(AuthenticatableContract $user): bool
    {
        return self::$allowed;
    }

    public function columns(AuthenticatableContract $user): array
    {
        return [
            ['key' => 'name', 'label' => 'Name', 'required' => true],
            ['key' => 'email', 'label' => 'Email', 'required' => true],
        ];
    }

    public function rules(AuthenticatableContract $user): array
    {
        return ['name' => ['required', 'string'], 'email' => ['required', 'email']];
    }

    public function importRow(array $row, AuthenticatableContract $user): void
    {
        DB::table('dtimp_items')->insert($row);

        if (self::$afterCommit) {
            DB::afterCommit(self::$afterCommit);
        }
    }
}

/** Stands in for App\Domain\User\Actions\CreateUserAction. */
class DtImpCreateRecorder
{
    /** @var list<object> */
    public array $dtos = [];

    public function execute(object $dto): void
    {
        $this->dtos[] = $dto;

        DB::table('users')->insert(['name' => $dto->firstName, 'email' => $dto->email, 'password' => $dto->password]);
    }
}

/** Stands in for App\Domain\Role\Queries\RoleSelectOptionsQuery. */
class DtImpRoleQuery
{
    /** @return list<array{label: string, value: string}> */
    public function get(DtImpActor $user): array
    {
        return Role::query()
            ->where('sort_order', '>=', (int) $user->roles->min('sort_order'))
            ->orderBy('sort_order')
            ->get()
            ->map(fn (Role $role): array => ['label' => $role->name, 'value' => $role->name])
            ->all();
    }
}

const DTIMP_TABLES = ['dtimp_users', 'dtimp_items', 'activity_log', 'role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'];

const DTIMP_ROUTES = [
    'columns' => ['columns'],
    'template' => ['template'],
    'preview' => ['preview'],
    'run' => ['run'],
];

const DTIMP_ITEMS_MAPPING = ['name' => 0, 'email' => 1];

const DTIMP_USERS_HEADER = 'first_name,last_name,email,role,status';

const DTIMP_USERS_MAPPING = ['first_name' => 0, 'last_name' => 1, 'email' => 2, 'role' => 3, 'status' => 4];

function dtimpSchema(): void
{
    foreach (DTIMP_TABLES as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('dtimp_users', function (Blueprint $table): void {
        $table->id();
        $table->string('email')->unique();
        $table->string('password');
        $table->string('status')->default('active');
        $table->timestamp('password_changed_at')->nullable();
        $table->timestamps();
    });

    Schema::create('dtimp_items', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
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
            $table->unsignedBigInteger('model_id');
        });
    }

    Schema::create('role_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('permission_id');
        $table->unsignedBigInteger('role_id');
    });
}

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'permission.teams' => false,
        'auth.providers.users.model' => DtImpActor::class,
    ]);

    dtimpSchema();
    app()->register(PermissionServiceProvider::class);
    ApiExceptionHandler::register(new Exceptions(app(ExceptionHandler::class)));

    DtImpItemsAction::$allowed = true;
    DtImpItemsAction::$afterCommit = null;
    DatatableImports::register('dtimp-items', 'dtimp.import', DtImpItemsAction::class);

    foreach (['dtimp.import', 'users.import', 'users.create'] as $permission) {
        Permission::create(['name' => $permission, 'guard_name' => 'web']);
    }

    foreach (['dtimp-root' => 1, 'dtimp-manager' => 5, 'dtimp-member' => 10] as $role => $order) {
        Role::create(['name' => $role, 'guard_name' => 'web', 'sort_order' => $order]);
    }
});

afterEach(function (): void {
    DatatableImports::forget('dtimp-items');

    foreach (DTIMP_TABLES as $table) {
        Schema::dropIfExists($table);
    }
});

/** @param  list<string>  $permissions */
function dtimpActor(array $permissions = ['dtimp.import']): DtImpActor
{
    $user = DtImpActor::query()->create([
        'email' => 'actor@example.test',
        'password' => 'x',
        'password_changed_at' => now(),
    ])->refresh();

    $user->assignRole('dtimp-manager');

    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    return $user;
}

/** The `users` import with its App\ collaborators replaced. */
function dtimpUsersFakes(): DtImpCreateRecorder
{
    $recorder = new DtImpCreateRecorder;

    app()->instance('App\Domain\User\Actions\CreateUserAction', $recorder);
    app()->bind('App\Domain\Role\Queries\RoleSelectOptionsQuery', fn (): DtImpRoleQuery => new DtImpRoleQuery);

    // DefinitionService reads App\Models\Definition only on a cache miss.
    Cache::put('definitions', [app()->getLocale() => ['userStatus' => [
        ['value' => 'active', 'label' => 'Active'],
        ['value' => 'inactive', 'label' => 'Inactive'],
        ['value' => 'banned', 'label' => 'Banned'],
    ]]], 3600);

    return $recorder;
}

function dtimpCsv(string $content, string $name = 'rows.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

function dtimpItemsCsv(string ...$rows): UploadedFile
{
    return dtimpCsv("name,email\n".implode("\n", $rows)."\n");
}

/** @param  array<string, mixed>|null  $payload  null sends a valid file and mapping */
function dtimpCall(string $route, string $key = 'dtimp-items', ?array $payload = null): TestResponse
{
    $url = route("datatable-imports.{$route}", $key);

    if (in_array($route, ['columns', 'template'], true)) {
        return test()->getJson($url);
    }

    $payload ??= ['file' => dtimpItemsCsv('Ada,ada@example.test')]
        + ($route === 'run' ? ['mapping' => DTIMP_ITEMS_MAPPING] : []);

    return test()->post($url, $payload, ['Accept' => 'application/json']);
}

function dtimpNothingWritten(): void
{
    expect(DB::table('dtimp_items')->count())->toBe(0)
        ->and(DB::table('users')->count())->toBe(0)
        ->and(DB::table('activity_log')->count())->toBe(0);
}

/** @return list<string> */
function dtimpErrorKeys(TestResponse $response): array
{
    $response->assertStatus(422);

    return array_keys($response->json('errors'));
}

/** Source of a class without comments, so that prose cannot satisfy a contract. */
function dtimpCode(string $path): string
{
    return implode('', array_map(
        fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
        token_get_all((string) file_get_contents(dirname(__DIR__, 3).'/'.$path)),
    ));
}

// ──────────────────────────────────────────────────────────────────────────────
// Endpoints — who is refused
// ──────────────────────────────────────────────────────────────────────────────

it('lets a permitted actor through all four routes (positive control)', function (string $route): void {
    $this->actingAs(dtimpActor());

    dtimpCall($route)->assertOk();
})->with(DTIMP_ROUTES);

it('refuses a guest', function (string $route): void {
    dtimpCall($route)->assertUnauthorized();

    dtimpNothingWritten();
})->with(DTIMP_ROUTES);

it('refuses an actor without the import permission', function (string $route): void {
    $this->actingAs(dtimpActor(permissions: []));

    dtimpCall($route)->assertForbidden();

    dtimpNothingWritten();
})->with(DTIMP_ROUTES);

it('refuses when the action itself says no', function (string $route): void {
    DtImpItemsAction::$allowed = false;
    $this->actingAs(dtimpActor());

    dtimpCall($route)->assertForbidden();

    dtimpNothingWritten();
})->with(DTIMP_ROUTES);

it('refuses the users import to an actor who may import but not create users', function (string $route): void {
    $recorder = dtimpUsersFakes();
    $this->actingAs(dtimpActor(permissions: ['users.import']));

    $file = dtimpCsv(DTIMP_USERS_HEADER."\nAda,Lovelace,ada@example.test,dtimp-member,active\n");

    dtimpCall($route, 'users', ['file' => $file, 'mapping' => DTIMP_USERS_MAPPING])->assertForbidden();

    expect($recorder->dtos)->toBe([]);
    dtimpNothingWritten();
})->with(DTIMP_ROUTES);

it('answers 404 for an unknown import key', function (string $route): void {
    $this->actingAs(dtimpActor());

    dtimpCall($route, 'nope')->assertNotFound();

    dtimpNothingWritten();
})->with(DTIMP_ROUTES);

it('refuses a wrong extension and an oversized file', function (string $route, string $name, int $maxKilobytes): void {
    config(['starter-kit.datatable.import_max_kilobytes' => $maxKilobytes]);
    $this->actingAs(dtimpActor());

    // Valid CSV content of about 3 KB: only the name or the size is at fault.
    $file = dtimpCsv("name,email\n".str_repeat('A', 3000).",ada@example.test\n", $name);

    $response = dtimpCall($route, payload: ['file' => $file, 'mapping' => DTIMP_ITEMS_MAPPING]);

    expect(dtimpErrorKeys($response))->toBe(['file']);
    dtimpNothingWritten();
})->with(['preview', 'run'])->with([
    'wrong extension' => ['rows.xlsx', 2048],
    'oversized' => ['rows.csv', 1],
]);

it('refuses a run without a mapping', function (): void {
    $this->actingAs(dtimpActor());

    $response = dtimpCall('run', payload: ['file' => dtimpItemsCsv('Ada,ada@example.test')]);

    expect(dtimpErrorKeys($response))->toBe(['mapping']);
    dtimpNothingWritten();
});

// ──────────────────────────────────────────────────────────────────────────────
// Data — every row or none
// ──────────────────────────────────────────────────────────────────────────────

it('writes nothing when one row is bad and names the row and column', function (): void {
    $this->actingAs(dtimpActor());

    $response = dtimpCall('run', payload: [
        'file' => dtimpItemsCsv('Ada,ada@example.test', 'Bob,not-an-email', 'Cem,cem@example.test'),
        'mapping' => DTIMP_ITEMS_MAPPING,
    ]);

    expect(dtimpErrorKeys($response))->toBe(['rows.3.email']);
    dtimpNothingWritten();
});

it('writes every row of a valid file and one audit entry without cell values', function (): void {
    $actor = dtimpActor();
    $this->actingAs($actor);

    dtimpCall('run', payload: [
        'file' => dtimpItemsCsv('Zeynep,zeynep@example.test', 'Quentin,quentin@example.test'),
        'mapping' => DTIMP_ITEMS_MAPPING,
    ])->assertOk()->assertJsonPath('data.imported', 2);

    expect(DB::table('dtimp_items')->orderBy('id')->pluck('email')->all())
        ->toBe(['zeynep@example.test', 'quentin@example.test'])
        ->and(DB::table('activity_log')->count())->toBe(1);

    $entry = DB::table('activity_log')->first();

    expect($entry->log_name)->toBe('audit')
        ->and($entry->event)->toBe('import')
        ->and($entry->description)->toBe('datatable.import')
        ->and((int) $entry->causer_id)->toBe($actor->id)
        ->and(json_decode($entry->properties, true))->toBe(['resource' => 'dtimp-items', 'rows' => 2])
        ->and(strtolower((string) json_encode($entry)))->not->toContain('zeynep')
        ->not->toContain('quentin');
});

it('reports a stored import as done when an after-commit listener fails', function (): void {
    $this->actingAs(dtimpActor());
    DtImpItemsAction::$afterCommit = fn () => throw new RuntimeException('queue is down');

    dtimpCall('run', payload: ['file' => dtimpItemsCsv('Ada,ada@example.test'), 'mapping' => DTIMP_ITEMS_MAPPING])
        ->assertOk()->assertJsonPath('data.imported', 1);

    expect(DB::table('dtimp_items')->count())->toBe(1)
        ->and(DB::table('activity_log')->count())->toBe(1);
});

it('turns a duplicate created between preview and run into a row error', function (): void {
    $this->actingAs(dtimpActor());
    $rows = ['Ada,ada@example.test', 'Bob,bob@example.test'];

    dtimpCall('preview', payload: ['file' => dtimpItemsCsv(...$rows)])
        ->assertOk()->assertJsonPath('data.error_count', 0);

    DB::table('dtimp_items')->insert(['name' => 'Other', 'email' => 'bob@example.test']);

    $response = dtimpCall('run', payload: ['file' => dtimpItemsCsv(...$rows), 'mapping' => DTIMP_ITEMS_MAPPING]);

    expect(dtimpErrorKeys($response))->toBe(['rows.3'])
        // Row 2 was written before row 3 hit the constraint: it is rolled back.
        ->and(DB::table('dtimp_items')->pluck('name')->all())->toBe(['Other'])
        ->and(DB::table('activity_log')->count())->toBe(0);
});

it('reports a user created between preview and run on the email cell', function (): void {
    $recorder = dtimpUsersFakes();
    $this->actingAs(dtimpActor(permissions: ['users.import', 'users.create']));
    $file = fn (): UploadedFile => dtimpCsv(DTIMP_USERS_HEADER."\nAda,Lovelace,ada@example.test,dtimp-member,active\n");

    dtimpCall('preview', 'users', ['file' => $file()])->assertOk()->assertJsonPath('data.error_count', 0);

    DB::table('users')->insert(['name' => 'Other', 'email' => 'ada@example.test', 'password' => 'x']);

    $response = dtimpCall('run', 'users', ['file' => $file(), 'mapping' => DTIMP_USERS_MAPPING]);

    expect(dtimpErrorKeys($response))->toBe(['rows.2.email'])
        ->and($recorder->dtos)->toBe([])
        ->and(DB::table('activity_log')->count())->toBe(0);
});

// ──────────────────────────────────────────────────────────────────────────────
// The users import
// ──────────────────────────────────────────────────────────────────────────────

it('refuses a role the actor may not assign, as a row error', function (): void {
    $recorder = dtimpUsersFakes();
    $this->actingAs(dtimpActor(permissions: ['users.import', 'users.create']));

    $response = dtimpCall('run', 'users', [
        'file' => dtimpCsv(DTIMP_USERS_HEADER."\nAda,L,ada@example.test,dtimp-member,active\nBob,M,bob@example.test,dtimp-root,active\n"),
        'mapping' => DTIMP_USERS_MAPPING,
    ]);

    expect(dtimpErrorKeys($response))->toBe(['rows.3.role'])
        ->and($recorder->dtos)->toBe([]);
    dtimpNothingWritten();
});

it('takes no password column and makes an unmapped or empty status active', function (): void {
    $recorder = dtimpUsersFakes();
    $actor = dtimpActor(permissions: ['users.import', 'users.create']);
    $this->actingAs($actor);

    expect(array_column(dtimpCall('columns', 'users')->assertOk()->json('data.columns'), 'key'))
        ->toBe(['first_name', 'last_name', 'email', 'role', 'status']);

    $mapping = DTIMP_USERS_MAPPING;
    unset($mapping['status']);

    dtimpCall('run', 'users', [
        'file' => dtimpCsv(DTIMP_USERS_HEADER."\nAda,L,ada@example.test,dtimp-member,banned\n"),
        'mapping' => $mapping,
    ])->assertOk();

    dtimpCall('run', 'users', [
        'file' => dtimpCsv(DTIMP_USERS_HEADER."\nBob,M,bob@example.test,dtimp-member,\n"),
        'mapping' => DTIMP_USERS_MAPPING,
    ])->assertOk();

    // Control: a mapped status is not overwritten.
    dtimpCall('run', 'users', [
        'file' => dtimpCsv(DTIMP_USERS_HEADER."\nCem,N,cem@example.test,dtimp-member,inactive\n"),
        'mapping' => DTIMP_USERS_MAPPING,
    ])->assertOk();

    expect(array_column($recorder->dtos, 'status'))->toBe(['active', 'active', 'inactive']);
});

it('registers the users import under users.import and asks users.create on top', function (): void {
    expect(DatatableImports::get('users'))->toBe([
        'permission' => 'users.import',
        'action' => 'App\Domain\User\Actions\ImportUsersAction',
    ]);

    $action = new ImportUsersAction;

    expect($action->authorize(dtimpActor(permissions: ['users.import'])))->toBeFalse();

    DtImpActor::query()->firstOrFail()->givePermissionTo('users.create');

    expect($action->authorize(DtImpActor::query()->firstOrFail()))->toBeTrue();
});

it('resolves the create action, DTO and role query by their App names', function (): void {
    $code = dtimpCode('src/Domain/User/Actions/ImportUsersAction.php');

    expect($code)->toContain("app('App\\Domain\\User\\Actions\\CreateUserAction')")
        ->toContain("\$dto = 'App\\Domain\\User\\DTOs\\UserDTO';")
        ->toContain('$dto::fromArray(')
        ->toContain("app('App\\Domain\\Role\\Queries\\RoleSelectOptionsQuery')->get(\$user)")
        ->toContain('Rule::in(array_keys($this->roleOptions($user)))')
        ->not->toContain('use Lvntr\\StarterKit\\Domain\\User\\DTOs')
        ->not->toContain('use Lvntr\\StarterKit\\Domain\\Role')
        ->not->toContain('new CreateUserAction');
});

it('keeps the role hierarchy in the shipped role query', function (): void {
    $code = dtimpCode('src/Domain/Role/Queries/RoleSelectOptionsQuery.php');

    expect($code)->toContain('if (! $user->hasRole(RoleEnum::SystemAdmin)) {')
        ->toContain("\$query->where('sort_order', '>=', (int) \$userMinSortOrder);")
        ->toMatch('/if \(\$userMinSortOrder === null\) \{\s*return \[\];\s*\}/');
});

it('sends the vendor UserCreated only after a commit, never after a rollback', function (): void {
    expect(is_subclass_of(UserCreated::class, ShouldDispatchAfterCommit::class))->toBeTrue();

    $seen = 0;
    // The shipped audit listener would read the unset properties.
    Event::forget(UserCreated::class);
    Event::listen(UserCreated::class, function () use (&$seen): void {
        $seen++;
    });
    // The constructor needs App\Models\User.
    $event = (new ReflectionClass(UserCreated::class))->newInstanceWithoutConstructor();

    expect(fn () => DB::transaction(function () use ($event): void {
        event($event);

        throw new RuntimeException('rolled back');
    }))->toThrow(RuntimeException::class, 'rolled back');

    expect($seen)->toBe(0);

    DB::transaction(function () use ($event, &$seen): void {
        event($event);

        expect($seen)->toBe(0);
    });

    expect($seen)->toBe(1);
});
