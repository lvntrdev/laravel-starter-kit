<?php

/*
|--------------------------------------------------------------------------
| Settings > Storage — who may point a disk somewhere else
|--------------------------------------------------------------------------
|
| Runs the shipped route file with its real middleware: choosing the active disk
| needs settings.update, a provider's address and keys also system_admin and a
| recent password.
|
*/

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

class StorageAccessTestUser extends User
{
    public string $role = 'admin';

    public function hasRole($roles, ?string $guard = null): bool
    {
        return $this->role === $roles;
    }
}

function storageAccessActAs(string $role): void
{
    $user = (new StorageAccessTestUser)->forceFill(['id' => 'a0000000-0000-4000-8000-000000000001', 'email' => 'ayse@example.test']);
    $user->role = $role;

    test()->actingAs($user);
}

/** @return array<string, mixed> */
function storageAccessStored(): array
{
    return app(SettingService::class)->getGroup('storage');
}

beforeEach(function (): void {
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

    $this->abilities = ['settings.update'];
    Gate::before(fn ($user, string $ability): bool => in_array($ability, $this->abilities, true));

    config()->set('activitylog.enabled', false);
    config()->set('filesystems.disks.local', ['driver' => 'local', 'root' => storage_path('app')]);

    Route::get('/user/confirm-password', fn () => 'confirm')->name('password.confirm');
    Route::middleware(['web', 'auth'])->group(dirname(__DIR__, 3).'/stubs/routes/web/settings-route.php');
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    CheckResourcePermission::flushCache();
    Schema::dropIfExists('permissions');
});

it('refuses provider fields from an administrator who is not system_admin', function (string $field, ?string $value): void {
    storageAccessActAs('admin');

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('settings.update.storage'), ['media_disk' => 'local', $field => $value])
        ->assertForbidden();

    expect(storageAccessStored())->toBe([]);
})->with([
    'address' => ['spaces_endpoint', 'https://storage.example.test'],
    'public address' => ['r2_url', 'https://files.example.test'],
    'bucket' => ['hetzner_bucket', 'other'],
    'cleared key' => ['aws_key', null],
]);

it('asks a system_admin for a recent password before it saves a provider', function (): void {
    storageAccessActAs('system_admin');
    $payload = ['aws_bucket' => 'files'];

    $this->put(route('settings.update.storage'), $payload)->assertRedirect(route('password.confirm'));
    $this->putJson(route('settings.update.storage'), $payload)->assertStatus(423);
    expect(storageAccessStored())->toBe([]);

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('settings.update.storage'), $payload)
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    expect(storageAccessStored()['aws_bucket'])->toBe('files');
});

it('still lets settings.update choose the active disk without a password', function (): void {
    storageAccessActAs('admin');

    $this->put(route('settings.update.storage'), ['media_disk' => 'local'])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

    expect(storageAccessStored()['media_disk'])->toBe('local');
});

it('refuses system_admin without settings.update', function (): void {
    storageAccessActAs('system_admin');
    $this->abilities = [];

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('settings.update.storage'), ['aws_bucket' => 'files'])
        ->assertForbidden();
});

/*
| Mail and two-factor: together they were a way into any account. Reset links
| went to a server the operator chose, and nothing asked for a second factor.
*/

it('takes the mail server only from a system_admin', function (): void {
    $payload = [
        'mailer' => 'smtp', 'host' => 'smtp.example.test', 'port' => 587, 'username' => 'box', 'password' => 'typed-value',
        'encryption' => 'tls', 'from_address' => 'panel@example.test', 'from_name' => 'Panel',
    ];

    storageAccessActAs('admin');
    $this->put(route('settings.update.mail'), $payload)->assertForbidden();
    expect(app(SettingService::class)->getGroup('mail'))->toBe([]);

    storageAccessActAs('system_admin');
    $this->put(route('settings.update.mail'), $payload)->assertRedirect()->assertSessionHasNoErrors();
    expect(app(SettingService::class)->getGroup('mail')['host'])->toBe('smtp.example.test');
});

it('lets only a system_admin switch two-factor off', function (mixed $off): void {
    $payload = ['registration' => true, 'email_verification' => true, 'two_factor' => $off, 'password_reset' => true];
    storageAccessActAs('admin');

    // On by default, without a stored row.
    $this->put(route('settings.update.auth'), $payload)->assertForbidden();
    expect(app(SettingService::class)->getGroup('auth'))->toBe([]);

    // Every other sign-in setting stays open to settings.update.
    $this->put(route('settings.update.auth'), ['two_factor' => true, 'registration' => false] + $payload)
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(app(SettingService::class)->getGroup('auth')['registration'])->toBe('0');

    // Already off: the form sends it back unchanged.
    app(SettingService::class)->setValue('auth.two_factor', '0');
    $this->put(route('settings.update.auth'), $payload)->assertRedirect()->assertSessionHasNoErrors();
})->with(['boolean' => false, 'string' => '0']);

it('lets a system_admin switch two-factor off', function (): void {
    Schema::table('users', function (Blueprint $table): void {
        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'deleted_at'] as $column) {
            if (! Schema::hasColumn('users', $column)) {
                $table->text($column)->nullable();
            }
        }
    });
    storageAccessActAs('system_admin');

    $this->put(route('settings.update.auth'), ['registration' => true, 'email_verification' => true, 'two_factor' => false, 'password_reset' => true])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(app(SettingService::class)->getGroup('auth')['two_factor'])->toBe('0');
});
