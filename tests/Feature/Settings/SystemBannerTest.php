<?php

/*
|--------------------------------------------------------------------------
| Settings > Announcement — the write route and the shared Inertia prop
|--------------------------------------------------------------------------
*/

use App\Models\Setting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Lvntr\StarterKit\Domain\Setting\Queries\SettingsDefaultsQuery;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

class SystemBannerTestUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function systemBannerPayload(array $overrides = []): array
{
    return $overrides + [
        'enabled' => true,
        'message' => 'Maintenance tonight at 02:00',
        'severity' => 'warn',
        'dismissible' => true,
        'starts_at' => null,
        'ends_at' => null,
    ];
}

/** @return array{version: string, message: string, severity: string, dismissible: bool}|null What the page receives. */
function sharedSystemBanner(): ?array
{
    return value(Inertia::getShared('systemBanner'));
}

beforeEach(function (): void {
    $this->travelTo('2026-12-24 12:00:00');

    // check.permission looks the ability up in the permissions table first.
    Schema::create('permissions', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });
    DB::table('permissions')->insert(['name' => 'settings.update', 'guard_name' => 'web']);
    config()->set('permission.table_names.permissions', 'permissions');
    CheckResourcePermission::flushCache();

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

    $this->abilities = ['settings.update'];
    Gate::before(fn ($user, string $ability): bool => in_array($ability, $this->abilities, true));

    $this->actingAs(SystemBannerTestUser::query()->create([
        'name' => 'Ayse', 'email' => 'ayse@example.test', 'password' => 'x',
    ])->refresh());
});

afterEach(function (): void {
    CheckResourcePermission::flushCache();
    Schema::dropIfExists('permissions');
    Schema::dropIfExists('activity_log');
});

it('refuses the write without settings.update', function (): void {
    $this->abilities = ['settings.read'];

    $this->putJson('/settings/system-banner', systemBannerPayload())->assertForbidden();

    expect(sharedSystemBanner())->toBeNull();
});

it('shows the saved announcement to a signed-in user and not to a guest', function (): void {
    expect(sharedSystemBanner())->toBeNull();

    $this->put('/settings/system-banner', systemBannerPayload())
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Announcement updated.');

    expect(sharedSystemBanner())->toMatchArray([
        'message' => 'Maintenance tonight at 02:00', 'severity' => 'warn', 'dismissible' => true,
    ]);

    app('request')->setUserResolver(fn () => null);

    expect(sharedSystemBanner())->toBeNull();
});

it('hides an announcement that is switched off but keeps its text for the form', function (): void {
    $this->put('/settings/system-banner', systemBannerPayload(['enabled' => false]))->assertSessionHasNoErrors();

    expect(sharedSystemBanner())->toBeNull()
        ->and(app(SettingsDefaultsQuery::class)->all()['system_banner'])->toMatchArray([
            'enabled' => false, 'message' => 'Maintenance tonight at 02:00',
        ]);
});

it('shows it only between the start and the end', function (): void {
    // One instant with an offset, one as the browser sends it.
    $this->put('/settings/system-banner', systemBannerPayload([
        'starts_at' => '2026-12-24T15:30:00+03:00', 'ends_at' => '2026-12-24T13:00:00.000Z',
    ]))->assertSessionHasNoErrors();

    expect(app(SettingsDefaultsQuery::class)->systemBanner())->toMatchArray([
        'starts_at' => '2026-12-24T12:30:00+00:00', 'ends_at' => '2026-12-24T13:00:00+00:00',
    ])->and(sharedSystemBanner())->toBeNull();

    $this->travelTo('2026-12-24 12:31:00');
    expect(sharedSystemBanner())->not->toBeNull();

    $this->travelTo('2026-12-24 13:00:01');
    expect(sharedSystemBanner())->toBeNull();
});

it('reads a time without an offset in the display timezone', function (): void {
    config()->set('app.display_timezone', 'Europe/Istanbul');

    $this->put('/settings/system-banner', systemBannerPayload(['starts_at' => '2026-12-24 15:30']))
        ->assertSessionHasNoErrors();

    expect(app(SettingsDefaultsQuery::class)->systemBanner()['starts_at'])->toBe('2026-12-24T12:30:00+00:00');
});

it('compares the dates as they are stored', function (): void {
    config()->set('app.display_timezone', 'Europe/Istanbul');

    // 12:00 and 14:00 in UTC.
    $this->put('/settings/system-banner', systemBannerPayload(['starts_at' => '2026-12-24 15:00', 'ends_at' => '2026-12-24T14:00:00Z']))
        ->assertSessionHasNoErrors();

    // 12:00 and 11:00 in UTC.
    $this->putJson('/settings/system-banner', systemBannerPayload(['starts_at' => '2026-12-24T12:00:00Z', 'ends_at' => '2026-12-24 14:00']))
        ->assertJsonValidationErrors(['ends_at']);
});

it('refuses invalid input', function (array $overrides, string $field): void {
    $this->putJson('/settings/system-banner', systemBannerPayload($overrides))
        ->assertUnprocessable()->assertOnlyJsonValidationErrors([$field]);
})->with([
    'no message while on' => [['message' => ' '], 'message'],
    'message too long' => [['message' => str_repeat('a', 501)], 'message'],
    'unknown type' => [['severity' => 'success'], 'severity'],
    'not a date' => [['starts_at' => 'soon', 'ends_at' => '2026-12-25T09:00:00Z'], 'starts_at'],
    'end before start' => [['starts_at' => '2026-12-25T10:00:00Z', 'ends_at' => '2026-12-25T09:00:00Z'], 'ends_at'],
]);

it('accepts an end without a start', function (): void {
    $this->put('/settings/system-banner', systemBannerPayload(['ends_at' => '2026-12-24T13:00:00Z']))
        ->assertSessionHasNoErrors();

    expect(sharedSystemBanner())->not->toBeNull();
});

it('gives changed content a new version and the same content the same one', function (): void {
    $version = function (array $overrides = []): string {
        $this->put('/settings/system-banner', systemBannerPayload($overrides))->assertSessionHasNoErrors();

        return sharedSystemBanner()['version'];
    };

    $first = $version();

    expect($version())->toBe($first)
        ->and($version(['message' => 'Done']))->not->toBe($first)
        ->and($version(['severity' => 'danger']))->not->toBe($first)
        ->and($version(['ends_at' => '2026-12-24T14:00:00Z']))->not->toBe($first);
});

it('shows nothing and does not throw when the settings cannot be read', function (): void {
    app(SettingService::class)->setGroup('system_banner', ['enabled' => '1', 'message' => 'x', 'starts_at' => 'not a date']);
    expect(sharedSystemBanner())->toBeNull();

    Schema::drop('settings');
    Cache::flush();
    expect(sharedSystemBanner())->toBeNull();
});

it('shows a fixed warning in place of the announcement while the site is down', function (): void {
    // Not the file driver: a leftover `down` file would break later runs.
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    $this->put('/settings/system-banner', systemBannerPayload())->assertSessionHasNoErrors();

    app()->maintenanceMode()->activate(['secret' => 'x']);
    expect(sharedSystemBanner())->toBe([
        'version' => 'maintenance',
        'message' => 'Maintenance mode is on. Visitors cannot use the site.',
        'severity' => 'warn',
        'dismissible' => false,
    ]);

    app()->maintenanceMode()->deactivate();
    expect(sharedSystemBanner())->toMatchArray(['message' => 'Maintenance tonight at 02:00', 'dismissible' => true]);
});

it('shows nothing and does not throw when the maintenance state cannot be read', function (): void {
    $this->put('/settings/system-banner', systemBannerPayload())->assertSessionHasNoErrors();
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'missing-store']);

    expect(sharedSystemBanner())->toBeNull();
});
