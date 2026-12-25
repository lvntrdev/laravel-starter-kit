<?php

/*
|--------------------------------------------------------------------------
| MakeDomainCommand — --dry-run, the wizard and field types
|--------------------------------------------------------------------------
|
| A preview is only worth something when it is true: the paths it lists are
| compared with the paths a real run then creates or changes in the same tree.
|
| bootGeneratorTree() lives in MakeDomainCommandTest.php, so run the directory
| (tests/Feature/Generator), not this file alone.
|
*/

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;

afterEach(function () {
    if (isset($this->generatorTree)) {
        (new Filesystem)->deleteDirectory($this->generatorTree);
    }
});

/** A throwaway app holding the three shipped files the generator edits in place. */
function gdrTree(): string
{
    $dir = bootGeneratorTree();

    foreach (['app/Providers/DomainServiceProvider.php', 'config/permission-resources.php', 'resources/js/types/index.ts'] as $file) {
        (new Filesystem)->ensureDirectoryExists(dirname("{$dir}/{$file}"));
        copy(dirname(__DIR__, 3)."/stubs/{$file}", "{$dir}/{$file}");
    }

    return $dir;
}

/**
 * Every option of the command switched on.
 *
 * @return array<string, mixed>
 */
function gdrArgs(array $extra = []): array
{
    return $extra + [
        'name' => 'Shop/Order',
        '--fields' => 'name:string,email:string,password:string,qty:integer,paid:boolean,meta:json',
        '--id-type' => 'uuid',
        '--admin' => true,
        '--api' => true,
        '--events' => true,
        '--soft-deletes' => true,
        '--vue' => 'full',
        '--vue-fields' => true,
        '--with' => 'policy,factory,seeder,test,permissions,export',
        '--relations' => 'belongsTo:Owner,hasMany:Line,morphTo:payable',
        '--no-interaction' => true,
    ];
}

/** @return array<string, string|null> path → content hash (null for a directory) */
function gdrSnapshot(string $dir): array
{
    $tree = [];

    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    ) as $path => $entry) {
        $tree[substr($path, strlen($dir) + 1)] = $entry->isDir() ? null : md5_file($path);
    }

    ksort($tree);

    return $tree;
}

/** The migration is stamped with the second it was made in; the preview and the real run differ there. */
function gdrPath(string $path): string
{
    return (string) preg_replace('/\d{4}_\d{2}_\d{2}_\d{6}/', 'TIMESTAMP', $path);
}

/** @return array<string, list<string>> action → sorted paths */
function gdrPreview(array $args): array
{
    expect(Artisan::call('make:sk-domain', $args + ['--dry-run' => true]))->toBe(Command::SUCCESS);

    preg_match_all('/^  (create|update|skip) +(\S+)$/m', Artisan::output(), $lines, PREG_SET_ORDER);
    $listed = ['create' => [], 'update' => [], 'skip' => []];

    foreach ($lines as [, $action, $path]) {
        $listed[$action][] = gdrPath($path);
    }

    $all = array_merge(...array_values($listed));
    expect($all)->toBe(array_unique($all)); // each path once

    return array_map(function (array $paths): array {
        sort($paths);

        return $paths;
    }, $listed);
}

/** @return array{create: list<string>, update: list<string>} what a real run did to the files */
function gdrRealRun(string $dir, array $args): array
{
    $before = gdrSnapshot($dir);
    expect(Artisan::call('make:sk-domain', $args))->toBe(Command::SUCCESS);
    $changes = ['create' => [], 'update' => []];

    foreach (gdrSnapshot($dir) as $path => $hash) {
        if ($hash !== null && $hash !== ($before[$path] ?? null)) {
            $changes[array_key_exists($path, $before) ? 'update' : 'create'][] = gdrPath($path);
        }
    }

    return array_map(function (array $paths): array {
        sort($paths);

        return $paths;
    }, $changes);
}

// ── --dry-run ──────────────────────────────────────────────────────────────

it('--dry-run changes nothing and lists exactly what the real run then writes', function () {
    $dir = gdrTree();
    $before = gdrSnapshot($dir);

    $preview = gdrPreview(gdrArgs());

    expect(gdrSnapshot($dir))->toBe($before)
        ->and($preview['skip'])->toBe([])
        ->and($preview['update'])->toBe([
            'app/Providers/DomainServiceProvider.php',
            'config/permission-resources.php',
            'resources/js/types/index.ts',
        ])
        ->and($preview['create'])->toContain(
            'app/Models/Shop/Order.php',
            'database/factories/Shop/OrderFactory.php',
            'database/migrations/TIMESTAMP_create_shop_orders_table.php',
        );

    expect(gdrRealRun($dir, gdrArgs()))->toBe(['create' => $preview['create'], 'update' => $preview['update']]);
});

it('a run after another in one process starts from a clean state', function () {
    $dir = gdrTree();
    file_put_contents(
        $dir.'/database/migrations/2020_01_01_000000_create_orders_table.php',
        "<?php return fn (\$table) => \$table->string('label');",
    );
    $plain = ['--no-admin' => true, '--no-api' => true, '--no-events' => true, '--no-interaction' => true];
    $order = ['name' => 'Order', '--from-migration' => 'create_orders'] + $plain;

    Artisan::call('make:sk-domain', gdrArgs(['--dry-run' => true]));
    Artisan::call('make:sk-domain', $order + ['--dry-run' => true]);
    Artisan::call('make:sk-domain', $order);
    Artisan::call('make:sk-domain', ['name' => 'Note', '--fields' => 'body:text'] + $plain);

    expect(substr_count(file_get_contents($dir.'/app/Domain/Order/DTOs/OrderDTO.php'), 'public string $label'))->toBe(1)
        ->and(file_get_contents($dir.'/app/Models/Order.php'))->not->toContain('SoftDeletes')
        ->and(file_exists($dir.'/app/Policies/OrderPolicy.php'))->toBeFalse()
        ->and(glob($dir.'/database/migrations/*_create_notes_table.php'))->toHaveCount(1);
});

it('--dry-run plans the default factory and an existing-migration run without a new migration', function () {
    $dir = gdrTree();
    file_put_contents(
        $dir.'/database/migrations/2020_01_01_000000_create_orders_table.php',
        "<?php return fn (\$table) => \$table->string('label');",
    );

    $args = ['name' => 'Order', '--from-migration' => 'create_orders', '--no-admin' => true, '--no-api' => true, '--no-events' => true, '--no-interaction' => true];
    $preview = gdrPreview($args);

    expect($preview['create'])->toContain('database/factories/OrderFactory.php')
        ->and(implode("\n", $preview['create']))->not->toContain('migrations')
        ->and(gdrRealRun($dir, $args)['create'])->toBe($preview['create']);
});

it('a second --dry-run lists the generated files as skipped', function () {
    $dir = gdrTree();
    $args = gdrArgs(['--relations' => null]);
    $first = gdrRealRun($dir, $args);
    $written = [...$first['create'], ...$first['update']];
    sort($written);

    expect(gdrPreview($args))->toBe(['create' => [], 'update' => [], 'skip' => $written])
        ->and(gdrRealRun($dir, $args))->toBe(['create' => [], 'update' => []]);
});

it('--dry-run stays true on a rerun over an edited tree', function () {
    $dir = gdrTree();
    gdrRealRun($dir, gdrArgs());

    // An edited migration is rewritten by a rerun, an edited page is not, a deleted file comes back.
    $migration = glob($dir.'/database/migrations/*_create_shop_orders_table.php')[0];
    file_put_contents($migration, file_get_contents($migration).'// edited');
    file_put_contents($dir.'/routes/web/shop_orders-route.php', '<?php // edited');
    unlink($dir.'/app/Policies/OrderPolicy.php');

    $preview = gdrPreview(gdrArgs());

    expect($preview['create'])->toBe(['app/Policies/OrderPolicy.php'])
        ->and($preview['update'])->toContain('database/migrations/TIMESTAMP_create_shop_orders_table.php')
        ->and($preview['skip'])->toContain('routes/web/shop_orders-route.php')
        ->and(gdrRealRun($dir, gdrArgs()))->toBe(['create' => $preview['create'], 'update' => $preview['update']]);
});

it('--dry-run asks no confirmation and prints file contents only with -v', function () {
    gdrTree();

    Artisan::call('make:sk-domain', gdrArgs(['--dry-run' => true]));
    $plain = Artisan::output();

    Artisan::call('make:sk-domain', gdrArgs(['--dry-run' => true, '-v' => true]));
    $verbose = Artisan::output();

    expect($plain)->toContain('Nothing was written.')
        ->not->toContain('created successfully')
        ->not->toContain('class OrderDTO')
        ->and($verbose)->toContain('readonly class OrderDTO extends BaseDTO')
        ->toContain('<script setup lang="ts">')            // not eaten as a console tag
        ->toContain("\$table->foreignId('owner_id')")      // the relations step saw the planned migration
        ->toContain('Nothing was written.');

    $this->artisan('make:sk-domain', array_diff_key(gdrArgs(['--dry-run' => true]), ['--no-interaction' => 1]))
        ->assertSuccessful(); // an unexpected question would fail here
});

// ── Wizard ─────────────────────────────────────────────────────────────────

/** Answers every question up to the extras: one field, the rest from options. */
function gdrWizardArgs(array $extra = []): array
{
    return $extra + [
        'name' => 'Gadget',
        '--id-type' => 'id',
        '--admin' => true,
        '--no-api' => true,
        '--no-events' => true,
        '--no-soft-deletes' => true,
        '--vue' => 'full',
        '--vue-fields' => true,
    ];
}

const GDR_FIELD_TYPES = ['string', 'integer', 'bigInteger', 'unsignedBigInteger', 'float', 'decimal', 'boolean', 'text', 'longText', 'json', 'date', 'dateTime', 'timestamp', 'translatable', 'media'];

it('the wizard offers the extras once and generates the chosen ones', function () {
    $dir = gdrTree();

    $this->artisan('make:sk-domain')
        ->expectsQuestion('📦 Domain (Model) name? (e.g.: Student, Product, Category)', 'Gadget')
        ->expectsQuestion('   Field 1 — name (empty = finish)', 'Unit Price')
        ->expectsChoice('   Field 1 — "unit_price" type', 'decimal', GDR_FIELD_TYPES)
        ->expectsQuestion('   Field 2 — name (empty = finish)', '')
        ->expectsChoice('   Model ID type?', 'ulid — ULID string', ['uuid — UUID v4 string', 'ulid — ULID string', 'id — auto-increment bigint'])
        ->expectsConfirmation('   Create Admin layer (Controller + Routes)?', 'yes')
        ->expectsConfirmation('   Create API layer (Controller + Routes)?', 'no')
        ->expectsConfirmation('   Create Event and Listener layer?', 'no')
        ->expectsConfirmation('   Add soft delete support?', 'no')
        ->expectsChoice('   Vue page generation?', 'full — Index (DataTable), Create, Edit, Form (FormBuilder)', [
            'full — Index (DataTable), Create, Edit, Form (FormBuilder)',
            'empty — Empty Index page only',
            'none — Skip Vue page generation',
        ])
        ->expectsConfirmation('   Include model fields in DataTable & FormBuilder?', 'yes')
        ->expectsChoice('   Optional extras?', ['policy', 'relations', 'export'], ['policy', 'factory', 'seeder', 'test', 'permissions', 'relations', 'export'])
        ->expectsChoice('   Relation 1 — type (empty = done)', 'belongsTo', ['done', 'belongsTo', 'hasMany', 'morphTo'])
        ->expectsQuestion('   Relation 1 — related Model name (StudlyCase, e.g. User)', 'Maker')
        ->expectsChoice('   Relation 2 — type (empty = done)', 'done', ['done', 'belongsTo', 'hasMany', 'morphTo'])
        ->expectsConfirmation('Proceed with this configuration?', 'yes')
        ->assertSuccessful();

    $migration = file_get_contents(glob($dir.'/database/migrations/*_create_gadgets_table.php')[0]);

    expect($migration)->toContain("\$table->ulid('id')", "\$table->decimal('unit_price', 10, 2)", "foreignId('maker_id')")
        ->and(file_exists($dir.'/app/Policies/GadgetPolicy.php'))->toBeTrue()
        ->and(file_exists($dir.'/database/seeders/GadgetSeeder.php'))->toBeFalse()
        ->and(file_get_contents($dir.'/app/Domain/Gadget/Queries/GadgetDatatableQuery.php'))->toContain('function export()')
        ->and(file_get_contents($dir.'/config/permission-resources.php'))->toContain("'gadgets' => null, // all abilities");
});

it('the wizard does not offer export without full Vue pages', function () {
    gdrTree();

    $this->artisan('make:sk-domain', gdrWizardArgs(['--vue' => 'empty', '--dry-run' => true]))
        ->expectsQuestion('   Field 1 — name (empty = finish)', '')
        ->expectsChoice('   Optional extras?', [], ['policy', 'factory', 'seeder', 'test', 'permissions', 'relations'], true)
        ->assertSuccessful();
});

it('an extras option in the call replaces the extras question', function (array $option) {
    gdrTree();

    // No expectation for the extras: asking would fail the test.
    $this->artisan('make:sk-domain', gdrWizardArgs($option + ['--dry-run' => true]))
        ->expectsQuestion('   Field 1 — name (empty = finish)', '')
        ->assertSuccessful();
})->with([
    '--with-policy' => [['--with-policy' => true]],
    '--with-export' => [['--with-export' => true]],
    '--with=' => [['--with' => 'factory']],
    '--relations=' => [['--relations' => 'hasMany:Part']],
]);

it('--no-interaction takes the defaults, and still fails without a name', function () {
    $dir = gdrTree();

    expect(Artisan::call('make:sk-domain', ['--no-interaction' => true]))->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('Domain name is required.')
        ->and(Artisan::call('make:sk-domain', ['name' => 'Gadget', '--no-interaction' => true]))->toBe(Command::SUCCESS)
        ->and(file_get_contents(glob($dir.'/database/migrations/*_create_gadgets_table.php')[0]))
        ->toContain("\$table->uuid('id')->primary();", "\$table->string('name');", '$table->softDeletes();')
        ->and(file_exists($dir.'/resources/js/pages/Admin/Gadgets/Create.vue'))->toBeTrue()
        ->and(file_exists($dir.'/app/Policies/GadgetPolicy.php'))->toBeFalse();
});

// ── --fields types ─────────────────────────────────────────────────────────

it('warns about an unknown field type and generates a string, with the rules it always had', function () {
    $dir = gdrTree();

    expect(Artisan::call('make:sk-domain', gdrWizardArgs(['--fields' => 'label:strng', '--no-interaction' => true])))->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain("Unknown type 'strng' for field 'label'")
        ->and(file_get_contents(glob($dir.'/database/migrations/*_create_gadgets_table.php')[0]))->toContain("\$table->string('label');")
        ->and(file_get_contents($dir.'/app/Http/Requests/Admin/Gadget/StoreGadgetRequest.php'))->toContain("'label' => ['required', 'string'],");
});

it('does not warn about known types and their aliases', function () {
    gdrTree();
    $fields = collect([...GDR_FIELD_TYPES, 'int', 'bool', 'double'])->map(fn (string $type) => strtolower("f_{$type}").":{$type}")->implode(',');

    Artisan::call('make:sk-domain', gdrWizardArgs(['--fields' => "plain,{$fields}", '--dry-run' => true, '--no-interaction' => true]));

    expect(Artisan::output())->not->toContain('Unknown type');
});

it('--from-migration hides secret-looking columns and leaves them out of the module', function () {
    $dir = gdrTree();
    file_put_contents(
        $dir.'/database/migrations/2020_01_01_000000_create_orders_table.php',
        "<?php return function (\$table) { \$table->string('label'); \$table->string('api_token'); \$table->rememberToken(); };",
    );

    Artisan::call('make:sk-domain', ['name' => 'Order', '--from-migration' => 'create_orders', '--no-admin' => true, '--no-api' => true, '--no-events' => true, '--no-interaction' => true]);

    $model = file_get_contents($dir.'/app/Models/Order.php');
    preg_match('/\$fillable = \[(.*?)\]/s', $model, $fillable);
    preg_match('/\$hidden = \[(.*?)\]/s', $model, $hidden);

    expect($fillable[1])->toContain("'label'")->not->toContain('token')
        ->and($hidden[1])->toContain("'api_token'")->toContain("'remember_token'")
        ->and(file_get_contents($dir.'/app/Domain/Order/DTOs/OrderDTO.php'))->not->toContain('api_token');
});

it('--from-migration stops when only secret columns are left', function () {
    $dir = gdrTree();
    file_put_contents(
        $dir.'/database/migrations/2020_01_01_000000_create_orders_table.php',
        "<?php return function (\$table) { \$table->id(); \$table->string('api_token')->nullable(); };",
    );

    $code = Artisan::call('make:sk-domain', ['name' => 'Order', '--from-migration' => 'create_orders', '--no-interaction' => true]);

    expect($code)->toBe(1)
        ->and(Artisan::output())->toContain('Nothing was written')
        ->and(file_exists($dir.'/app/Models/Order.php'))->toBeFalse();
});

it('--from-migration stops when an existing model would return a secret column', function (string $hidden, int $expected) {
    $dir = gdrTree();
    $name = 'SkProbeSecret'.$expected;
    file_put_contents(
        $dir.'/database/migrations/2020_01_01_000000_create_probes_table.php',
        "<?php return function (\$table) { \$table->string('label'); \$table->string('api_token'); };",
    );
    file_put_contents($dir."/app/Models/{$name}.php", "<?php namespace App\\Models; class {$name} extends \\Illuminate\\Database\\Eloquent\\Model { {$hidden} }");
    require $dir."/app/Models/{$name}.php";

    $code = Artisan::call('make:sk-domain', ['name' => $name, '--from-migration' => 'create_probes', '--no-admin' => true, '--no-api' => true, '--no-events' => true, '--no-interaction' => true]);

    expect($code)->toBe($expected)
        ->and(is_dir($dir."/app/Domain/{$name}"))->toBe($expected === 0);
})->with([
    'not hidden' => ['', 1],
    'hidden' => ["protected \$hidden = ['api_token'];", 0],
]);
