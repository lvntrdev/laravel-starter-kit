<?php

/*
|--------------------------------------------------------------------------
| MakeDomainCommand — --with-export
|--------------------------------------------------------------------------
|
| The generated query, controller and routes are loaded and called over HTTP
| against SQLite, behind the kit's own permission middleware.
|
| bootGeneratorTree() lives in MakeDomainCommandTest.php, so run the directory
| (tests/Feature/Generator), not this file alone.
|
| App\Models\User is deliberately not loaded: it would register a User-typed
| Gate::before for every later test (see UserExportTest).
|
*/

use App\Models\SkGenExport\Ticket;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Permission\Traits\HasRoles;
use Spatie\QueryBuilder\QueryBuilderServiceProvider;

class GexTestUser extends AuthUser
{
    use HasRoles;

    protected $table = 'users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}

afterEach(function () {
    CheckResourcePermission::flushCache(); // static, it would outlive this test

    if (isset($this->generatorTree)) {
        (new Filesystem)->deleteDirectory($this->generatorTree);
    }
});

/** A throwaway app with the shipped permission config, optionally with one more resource in it. */
function gexTree(string $resourceLine = ''): string
{
    $dir = bootGeneratorTree();
    mkdir($dir.'/config');
    file_put_contents($dir.'/config/permission-resources.php', str_replace(
        "        'dashboard' => ['read'],\n",
        "        'dashboard' => ['read'],\n{$resourceLine}",
        file_get_contents(dirname(__DIR__, 3).'/stubs/config/permission-resources.php'),
    ));

    return $dir;
}

/** @return array<string, mixed> */
function gexArgs(array $extra = []): array
{
    return $extra + [
        'name' => 'SkGenExport/Ticket',
        '--fields' => 'subject:string,amount:decimal,paid:boolean,password:string',
        '--id-type' => 'id',
        '--admin' => true,
        '--no-api' => true,
        '--no-events' => true,
        '--no-soft-deletes' => true,
        '--vue' => 'full',
        '--vue-fields' => true,
        '--with-export' => true,
        '--no-interaction' => true,
    ];
}

function gexTables(): void
{
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('timezone')->nullable();
        $table->timestamps();
    });

    Schema::create('permissions', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });

    Schema::create('roles', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });

    foreach (['permission' => 'model_has_permissions', 'role' => 'model_has_roles'] as $key => $pivot) {
        Schema::create($pivot, function (Blueprint $table) use ($key) {
            $table->unsignedBigInteger("{$key}_id");
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
    }

    Schema::create('role_has_permissions', function (Blueprint $table) {
        $table->unsignedBigInteger('permission_id');
        $table->unsignedBigInteger('role_id');
    });

    Schema::create('activity_log', function (Blueprint $table) {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer', 'causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });
}

/** @return list<list<string|null>> parsed CSV rows, BOM stripped */
function gexRows(string $csv): array
{
    return array_map(
        fn (string $line): array => str_getcsv($line, ',', '"', ''),
        explode("\n", trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $csv))),
    );
}

// ── The generated module, running ──────────────────────────────────────────

it('generates an export that streams the table as CSV and is closed without the permission', function () {
    $dir = gexTree();
    expect(Artisan::call('make:sk-domain', gexArgs()))->toBe(0);

    config()->set('permission.teams', false);
    config()->set('app.display_timezone', 'UTC');
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    app()->register(PermissionServiceProvider::class);
    app()->register(QueryBuilderServiceProvider::class); // reads ?sort and ?filter from the request
    CheckResourcePermission::flushCache();
    gexTables();
    (require glob($dir.'/database/migrations/*_create_sk_gen_export_tickets_table.php')[0])->up();

    // The two shipped classes the generated code builds on, then the generated ones.
    $stubs = dirname(__DIR__, 3).'/stubs';
    require_once $stubs.'/app/Http/Controllers/Controller.php';
    require_once $stubs.'/app/Http/Responses/DatatableQueryBuilder.php';
    require $dir.'/app/Models/SkGenExport/Ticket.php';
    require $dir.'/app/Http/Resources/Admin/SkGenExport/Ticket/TicketResource.php';
    require $dir.'/app/Domain/SkGenExport/Ticket/Queries/TicketDatatableQuery.php';
    require $dir.'/app/Http/Controllers/Admin/SkGenExport/TicketController.php';

    Route::middleware(['web', 'check.permission'])->group($dir.'/routes/web/sk_gen_export_tickets-route.php');
    Route::getRoutes()->refreshNameLookups();

    foreach ([['Broken lamp', 12.5, true], ['Late parcel', 7, false]] as [$subject, $amount, $paid]) {
        Ticket::query()->create(['subject' => $subject, 'amount' => $amount, 'paid' => $paid, 'password' => 'hash-never-exported']);
    }

    // Seeded, so the gate denies on the missing grant and not on an unknown permission.
    Permission::findOrCreate('sk_gen_export_tickets.read');
    Permission::findOrCreate('sk_gen_export_tickets.export');

    $reader = GexTestUser::query()->create(['name' => 'Reader', 'timezone' => null]);
    $reader->givePermissionTo('sk_gen_export_tickets.read');
    $exporter = GexTestUser::query()->create(['name' => 'Exporter', 'timezone' => null]);
    $exporter->givePermissionTo('sk_gen_export_tickets.read', 'sk_gen_export_tickets.export');

    expect(route('sk_gen_export_tickets.export', absolute: false))->toBe('/sk_gen_export_tickets/export');

    $this->actingAs($reader)->get('/sk_gen_export_tickets/dt')->assertOk();
    $this->actingAs($reader)->get('/sk_gen_export_tickets/export')->assertForbidden();
    expect(DB::table('activity_log')->count())->toBe(0);

    $response = $this->actingAs($exporter)->get('/sk_gen_export_tickets/export?sort=-subject')->assertOk();
    $csv = $response->streamedContent();
    $rows = gexRows($csv);

    expect($response->headers->get('Content-Type'))->toContain('text/csv')
        ->and($rows[0])->toBe(['ID', 'Subject', 'Amount', 'Paid', __('sk-common.created_at')])
        ->and(array_map(fn (array $row) => array_slice($row, 0, 4), array_slice($rows, 1)))->toBe([
            ['2', 'Late parcel', '7', '0'],
            ['1', 'Broken lamp', '12.5', '1'],
        ])
        ->and($csv)->not->toContain('hash-never-exported')
        ->and(DB::table('activity_log')->where('event', 'export')->count())->toBe(1);

    // Asking for the password column by name does not bring it back, in the file or in the table.
    $csv = $this->actingAs($exporter)->get('/sk_gen_export_tickets/export?columns=subject,password')->assertOk()->streamedContent();
    expect(gexRows($csv)[0])->toBe(['ID', 'Subject']);

    $table = $this->actingAs($exporter)->getJson('/sk_gen_export_tickets/dt?columns=subject,password&filter[search]=lamp')->assertOk();
    expect($table->json('data.columns.*.key'))->toBe(['subject', 'amount', 'paid', 'created_at'])
        ->and($table->json('data.data'))->toBe([['id' => 1, 'subject' => 'Broken lamp']]);

    // Neither does asking for no columns at all, nor sending the model itself.
    $full = $this->actingAs($reader)->getJson('/sk_gen_export_tickets/dt')->assertOk();
    expect($full->json('data.data.0'))->toHaveKey('subject')->not->toHaveKey('password')
        ->and(Ticket::query()->first()->toArray())->not->toHaveKey('password');
});

it('keeps the current password when an update leaves it empty', function () {
    $dir = gexTree();
    // Not the module above: its classes are already loaded, with other fields.
    expect(Artisan::call('make:sk-domain', gexArgs([
        'name' => 'SkGenExport/Account', '--fields' => 'title:string,password:string', '--with-export' => false, '--no-api' => false, '--api' => true,
    ])))->toBe(0);
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    app()->register(QueryBuilderServiceProvider::class);
    (require glob($dir.'/database/migrations/*_create_sk_gen_export_accounts_table.php')[0])->up();

    $stubs = dirname(__DIR__, 3).'/stubs';
    require_once $stubs.'/app/Http/Controllers/Controller.php';
    require_once $stubs.'/app/Http/Responses/DatatableQueryBuilder.php';
    spl_autoload_register($load = function (string $class) use ($dir): void {
        $file = $dir.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        str_starts_with($class, 'App\\') && is_file($file) && require_once $file;
    });
    Route::middleware('web')->group($dir.'/routes/web/sk_gen_export_accounts-route.php');
    Route::prefix('api')->middleware('api')->group($dir.'/routes/api/sk_gen_export_accounts-route.php');
    Route::getRoutes()->refreshNameLookups();

    DB::table('sk_gen_export_accounts')->insert(['title' => 'Old', 'password' => 'kept']);
    $row = fn (): array => (array) DB::table('sk_gen_export_accounts')->first(['title', 'password']);

    $this->put('/sk_gen_export_accounts/1', ['title' => 'Panel', 'password' => ''])->assertSessionHasNoErrors()->assertRedirect();
    expect($row())->toBe(['title' => 'Panel', 'password' => 'kept']);

    $this->putJson('/api/sk_gen_export_accounts/1', ['title' => 'Api', 'password' => null])->assertOk()->assertJsonMissingPath('data.password');
    expect($row())->toBe(['title' => 'Api', 'password' => 'kept']);

    $this->put('/sk_gen_export_accounts/1', ['title' => 'Panel', 'password' => 'long-enough-1', 'password_confirmation' => 'long-enough-1'])->assertSessionHasNoErrors();
    expect($row()['password'])->not->toBe('kept');

    // Without an export the table does not show, search or sort by it either.
    $this->getJson('/sk_gen_export_accounts/dt?filter[search]=long-enough')->assertOk()->assertJsonPath('data.data', []);
    expect(file_get_contents($dir.'/resources/js/pages/Admin/SkGenExport/Accounts/Index.vue'))->not->toContain("key('password')")
        ->and(file_get_contents($dir.'/resources/js/types/sk_gen_export_account.ts'))->not->toContain('password');
    spl_autoload_unregister($load);
});

it('publishes only the id when the table has no model fields', function () {
    $dir = gexTree();
    Artisan::call('make:sk-domain', gexArgs(['--vue-fields' => false, '--no-vue-fields' => true]));

    expect(file_get_contents($dir.'/app/Domain/SkGenExport/Ticket/Queries/TicketDatatableQuery.php'))->toContain("->columns(['id'])");
});

it('wires the export button and puts the route above the parameter routes', function () {
    $dir = gexTree();
    Artisan::call('make:sk-domain', gexArgs());

    $index = file_get_contents($dir.'/resources/js/pages/Admin/SkGenExport/Tickets/Index.vue');
    $routes = file_get_contents($dir.'/routes/web/sk_gen_export_tickets-route.php');

    expect($index)
        ->toContain("import { useCan } from '@/composables/useCan';")
        ->toContain('const { can } = useCan();')
        ->toContain(".exportable(can('sk_gen_export_tickets.export') ? skGenExportTickets.export.url() : null)")
        ->not->toContain("key('password')")
        ->and(strpos($routes, "Route::get('export', 'export')->name('export');"))->toBeLessThan(strpos($routes, "/data', 'data')"));
});

// ── Refused combinations ───────────────────────────────────────────────────

it('refuses an export without the Admin layer and full Vue pages before writing anything', function (array $args) {
    $dir = gexTree();
    $before = (new Filesystem)->allFiles($dir);

    expect(Artisan::call('make:sk-domain', gexArgs($args)))->toBe(1)
        ->and(Artisan::output())->toContain('--with-export needs the Admin layer and full Vue pages')
        ->and((new Filesystem)->allFiles($dir))->toEqual($before)
        ->and((new Filesystem)->directories($dir.'/app'))->toBe([$dir.'/app/Models']);
})->with([
    'no Admin' => [['--admin' => false, '--no-admin' => true]],
    'empty pages' => [['--vue' => 'empty']],
    'no pages, shorthand' => [['--vue' => 'none', '--with-export' => false, '--with' => 'export']],
    'dry run' => [['--vue' => 'none', '--dry-run' => true]],
]);

// ── Permission config ──────────────────────────────────────────────────────

it('registers the resource with the export ability and grants it to no role', function () {
    $dir = gexTree();
    $before = require $dir.'/config/permission-resources.php';

    Artisan::call('make:sk-domain', gexArgs());
    $after = require $dir.'/config/permission-resources.php';

    expect($after['resources'])->toBe(['sk_gen_export_tickets' => null] + $before['resources'])
        ->and(array_diff_key($after, ['resources' => 1, 'display_names' => 1]))->toBe(array_diff_key($before, ['resources' => 1, 'display_names' => 1]))
        ->and(Artisan::output())->not->toContain("has no 'export' ability");
});

it('says what to add when the registered resource has no export ability, and edits nothing', function (bool $dryRun) {
    $dir = gexTree("        'sk_gen_export_tickets' => ['create', 'read'],\n");
    $config = file_get_contents($dir.'/config/permission-resources.php');

    Artisan::call('make:sk-domain', gexArgs(['--dry-run' => $dryRun]));

    expect(Artisan::output())->toContain("'sk_gen_export_tickets' has no 'export' ability. Add 'export' to its list")
        ->and(file_get_contents($dir.'/config/permission-resources.php'))->toBe($config);
})->with(['real run' => false, 'dry run' => true]);

it('stays quiet when the registered resource already covers export', function (string $abilities) {
    gexTree("        'sk_gen_export_tickets' => {$abilities},\n");

    Artisan::call('make:sk-domain', gexArgs());

    expect(Artisan::output())->toContain('already registered')->not->toContain("Add 'export'");
})->with(['all abilities' => 'null', 'listed' => "['read', 'export']"]);
