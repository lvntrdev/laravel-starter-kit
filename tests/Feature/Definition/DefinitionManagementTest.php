<?php

use App\Models\Definition;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Domain\Definition\Actions\SyncDefinitionsAction;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;

/*
|--------------------------------------------------------------------------
| Settings > Definitions — system lock, custom lists, seeder sync
|--------------------------------------------------------------------------
|
| Two owners share one table: the app's seeder (system lists) and the panel
| (custom lists). Neither may destroy the other's rows. The table is built by
| the shipped migrations themselves.
|
*/

if (! class_exists(Definition::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/Definition.php';
}

class DefinitionTestUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}

function definitionMigrations(): array
{
    $files = [
        '2026_03_12_001950_create_definitions_table.php',
        '2026_12_22_100000_add_management_columns_to_definitions_table.php',
    ];

    return array_map(static fn (string $file): object => require __DIR__.'/../../../database/migrations/'.$file, $files);
}

/** @return array<string, list<array<int, mixed>>> */
function statusSeed(): array
{
    return ['status' => [
        ['active', 'Active', 0, 'en', 'success'],
        ['active', 'Aktif', 0, 'tr', 'success'],
        ['banned', 'Banned', 1, 'en', 'danger'],
        ['banned', 'Yasaklı', 1, 'tr', 'danger'],
    ]];
}

function departmentPayload(array $overrides = []): array
{
    return $overrides + [
        'key' => 'department',
        'value' => 'sales',
        'labels' => ['en' => 'Sales', 'tr' => 'Satış'],
        'severity' => 'info',
        'icon' => 'pi pi-tag',
        'is_active' => true,
    ];
}

function definitionId(string $key, string $value): int
{
    return (int) Definition::query()->where(compact('key', 'value'))->min('id');
}

beforeEach(function (): void {
    foreach (definitionMigrations() as $migration) {
        $migration->up();
    }

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });

    // check.permission looks the ability up in the permissions table first.
    Schema::create('permissions', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });
    DB::table('permissions')->insert([
        ['name' => 'settings.read', 'guard_name' => 'web'],
        ['name' => 'settings.update', 'guard_name' => 'web'],
    ]);
    config()->set('permission.table_names.permissions', 'permissions');
    CheckResourcePermission::flushCache();

    config()->set('app.languages', ['en' => 'English', 'tr' => 'Türkçe']);
    app(DefinitionService::class)->clearCache();

    $this->abilities = ['settings.read', 'settings.update'];
    Gate::before(fn ($user, string $ability): bool => in_array($ability, $this->abilities, true));

    $this->actingAs(DefinitionTestUser::query()->create([
        'name' => 'Ayse', 'email' => 'ayse@example.test', 'password' => 'x',
    ])->refresh());
});

afterEach(function (): void {
    app(DefinitionService::class)->clearCache();
    CheckResourcePermission::flushCache();
    Schema::dropIfExists('permissions');
    Schema::dropIfExists('activity_log');
    Schema::dropIfExists('definitions');
});

it('creates a list, groups its languages and serves it to forms at once', function (): void {
    $this->postJson(route('settings.definitions.add'), departmentPayload())
        ->assertCreated()->assertJsonPath('data.key', 'department');

    $this->getJson(route('settings.definitions.list'))->assertOk()
        ->assertJsonPath('data.languages', ['en' => 'English', 'tr' => 'Türkçe'])
        ->assertJsonPath('data.dictionaries.0.key', 'department')
        ->assertJsonPath('data.dictionaries.0.is_system', false)
        ->assertJsonPath('data.dictionaries.0.items.0.labels', ['en' => 'Sales', 'tr' => 'Satış']);

    expect(app(DefinitionService::class)->get('department')[0]['label'])->toBe('Sales');
});

it('refuses a duplicate value, a missing language and markup in the icon', function (): void {
    $this->postJson(route('settings.definitions.add'), departmentPayload())->assertCreated();

    $this->postJson(route('settings.definitions.add'), departmentPayload())->assertJsonValidationErrors('value');
    $this->postJson(route('settings.definitions.add'), departmentPayload(['value' => 'hr', 'labels' => ['en' => 'HR']]))
        ->assertJsonValidationErrors('labels.tr');
    $this->postJson(route('settings.definitions.add'), departmentPayload([
        'value' => 'hr', 'icon' => '<svg onload=alert(1)>',
    ]))->assertJsonValidationErrors('icon');

    expect(Definition::query()->count())->toBe(2);
});

it('restores a deleted value instead of colliding with its row', function (): void {
    $this->postJson(route('settings.definitions.add'), departmentPayload())->assertCreated();
    $this->deleteJson(route('settings.definitions.remove', definitionId('department', 'sales')))->assertOk();
    expect(Definition::query()->count())->toBe(0);

    $this->postJson(route('settings.definitions.add'), departmentPayload(['labels' => ['en' => 'Sales 2', 'tr' => 'Satış 2']]))
        ->assertCreated();

    expect(Definition::query()->where('lang', 'en')->value('label'))->toBe('Sales 2')
        ->and(Definition::withTrashed()->count())->toBe(2);
});

it('reorders a custom list and answers 409 to a stale one', function (): void {
    foreach (['sales', 'hr', '10'] as $value) {
        $this->postJson(route('settings.definitions.add'), departmentPayload(['value' => $value]))->assertCreated();
    }

    $this->putJson(route('settings.definitions.reorder'), ['key' => 'department', 'values' => ['10', 'sales', 'hr']])->assertOk();
    expect(array_column(app(DefinitionService::class)->get('department'), 'value'))->toEqual(['10', 'sales', 'hr']);

    $this->putJson(route('settings.definitions.reorder'), ['key' => 'department', 'values' => ['sales', 'hr']])->assertConflict();
});

it('reorders values that are loosely equal', function (): void {
    foreach (['1', '01', '1.0'] as $value) {
        $this->postJson(route('settings.definitions.add'), departmentPayload(['value' => $value]))->assertCreated();
    }

    $this->putJson(route('settings.definitions.reorder'), ['key' => 'department', 'values' => ['1.0', '01', '1']])->assertOk();
    expect(array_column(app(DefinitionService::class)->get('department'), 'value'))->toBe(['1.0', '01', '1']);
});

it('refuses to seed a system list over a customer list', function (): void {
    $this->postJson(route('settings.definitions.add'), departmentPayload())->assertCreated();

    $seed = ['department' => [['sales', 'Overwritten', 0, 'en']]];
    expect(fn () => app(SyncDefinitionsAction::class)->execute($seed))->toThrow(RuntimeException::class, 'department');

    $row = Definition::query()->where('lang', 'en')->first();
    expect($row->label)->toBe('Sales')->and((bool) $row->is_system)->toBeFalse();
});

it('locks a system list but lets its look change', function (): void {
    app(SyncDefinitionsAction::class)->execute(statusSeed());
    $id = definitionId('status', 'active');

    $this->postJson(route('settings.definitions.add'), departmentPayload(['key' => 'status']))->assertUnprocessable();
    $this->deleteJson(route('settings.definitions.remove', $id))->assertUnprocessable();
    $this->putJson(route('settings.definitions.reorder'), ['key' => 'status', 'values' => ['banned', 'active']])->assertUnprocessable();
    expect(Definition::query()->where('key', 'status')->count())->toBe(4);

    $this->putJson(route('settings.definitions.save', $id), [
        'labels' => ['en' => 'Enabled', 'tr' => 'Etkin'], 'severity' => 'green', 'icon' => null, 'is_active' => true,
    ])->assertOk();

    expect(Definition::query()->where(['value' => 'active', 'lang' => 'tr'])->value('label'))->toBe('Etkin');
});

it('keeps an inactive flag off a system entry', function (): void {
    app(SyncDefinitionsAction::class)->execute(statusSeed());

    $this->putJson(route('settings.definitions.save', definitionId('status', 'active')), [
        'labels' => ['en' => 'Active', 'tr' => 'Aktif'], 'is_active' => false,
    ]);

    expect(Definition::query()->where(['value' => 'active', 'lang' => 'en'])->value('is_active'))->toBeTrue();
});

it('re-seeds without touching panel edits or custom lists', function (): void {
    $sync = app(SyncDefinitionsAction::class);
    $sync->execute(statusSeed());
    $this->postJson(route('settings.definitions.add'), departmentPayload())->assertCreated();
    $this->putJson(route('settings.definitions.save', definitionId('status', 'active')), [
        'labels' => ['en' => 'Enabled', 'tr' => 'Etkin'], 'severity' => 'green', 'is_active' => true,
    ])->assertOk();

    // The next release renames "banned", drops nothing and changes the default of "active".
    $seed = statusSeed();
    $seed['status'][0][1] = 'Active v2';
    $seed['status'][2][1] = 'Blocked';
    $sync->execute($seed);

    $label = fn (string $value): string => Definition::query()->where(['value' => $value, 'lang' => 'en'])->value('label');
    expect($label('active'))->toBe('Enabled')
        ->and($label('banned'))->toBe('Blocked')
        ->and($label('sales'))->toBe('Sales');

    // An entry that leaves the seeder goes, the custom list stays.
    $sync->execute(['status' => array_slice($seed['status'], 0, 2)]);
    expect(Definition::query()->where('value', 'banned')->exists())->toBeFalse()
        ->and(Definition::query()->where('key', 'department')->count())->toBe(2);
});

it('drops a language that left the seeder, but not one the panel added', function (): void {
    $sync = app(SyncDefinitionsAction::class);
    $sync->execute(statusSeed());
    $langs = fn (string $value): array => Definition::query()->where('value', $value)->orderBy('lang')->pluck('lang')->all();

    // What the panel writes for a language that was switched on later.
    Definition::query()->where(['value' => 'active', 'lang' => 'en'])->sole()
        ->replicate()->forceFill(['lang' => 'de', 'label' => 'Aktiv', 'customized_at' => now()])->save();

    $sync->execute(['status' => array_values(array_filter(statusSeed()['status'], fn (array $item): bool => $item[3] === 'en'))]);

    expect($langs('active'))->toBe(['de', 'en'])->and($langs('banned'))->toBe(['en']);
});

it('installs a starter list once and leaves it to the panel', function (): void {
    $starters = ['tag' => [['vip', 'VIP', 0, 'en'], ['vip', 'VIP', 0, 'tr']]];
    $sync = app(SyncDefinitionsAction::class);

    $sync->execute([], $starters);
    $this->deleteJson(route('settings.definitions.remove', definitionId('tag', 'vip')))->assertOk();
    $sync->execute([], $starters);

    expect(Definition::query()->where('key', 'tag')->exists())->toBeFalse();
});

it('needs settings.read to list and settings.update to write', function (): void {
    $this->postJson(route('settings.definitions.add'), departmentPayload())->assertCreated();
    $id = definitionId('department', 'sales');

    $this->abilities = ['settings.read'];
    $this->getJson(route('settings.definitions.list'))->assertOk();
    $this->postJson(route('settings.definitions.add'), departmentPayload(['value' => 'hr']))->assertForbidden();
    $this->putJson(route('settings.definitions.save', $id), departmentPayload())->assertForbidden();
    $this->putJson(route('settings.definitions.reorder'), ['key' => 'department', 'values' => ['sales']])->assertForbidden();
    $this->deleteJson(route('settings.definitions.remove', $id))->assertForbidden();

    $this->abilities = [];
    $this->getJson(route('settings.definitions.list'))->assertForbidden();
});

it('rolls the management columns back', function (): void {
    definitionMigrations()[1]->down();

    expect(Schema::hasColumn('definitions', 'is_system'))->toBeFalse()
        ->and(Schema::hasColumn('definitions', 'customized_at'))->toBeFalse();
});
