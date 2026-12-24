<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Maintenance mode — the endpoints of Settings > Maintenance Mode
|--------------------------------------------------------------------------
|
| Real vendor routes, the real `down` and `up` commands and the framework's
| maintenance middleware, which runs before the `web` group. Storage points at
| a temporary folder: a `down` file left in Testbench's own skeleton would
| break every later run.
|
| The bypass cookie is read and sent back raw, as a browser does. The default
| test helpers decrypt and encrypt it and would hide an encrypted cookie. JSON
| requests of the test client carry no cookies, so the round trips use get().
|
*/

use App\Models\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Configuration\Exceptions as ExceptionConfiguration;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\Maintenance\MaintenanceState;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

const MNT_URL = '/settings/maintenance';

class MntPassThrough
{
    public function handle(mixed $request, Closure $next): mixed
    {
        return $next($request);
    }
}

class MntFailingUp extends Command
{
    protected $signature = 'up';

    public function handle(): int
    {
        return self::FAILURE;
    }
}

function mntUser(string $role): User
{
    $user = User::withoutEvents(fn (): User => User::query()->create([
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => "{$role}@maintenance.test", 'password' => 'x', 'status' => 'active',
    ]));
    $user->forceFill(['email_verified_at' => now()])->saveQuietly();
    Role::findOrCreate($role, 'web');

    return $user->assignRole($role)->refresh();
}

function mntEnable(): TestResponse
{
    return test()->withSession(['auth.password_confirmed_at' => time()])
        ->post(MNT_URL, [], ['Accept' => 'application/json']);
}

function mntSecret(): ?string
{
    return app()->maintenanceMode()->data()['secret'];
}

/** Sends the bypass cookie of this response with every later request. */
function mntKeepCookie(TestResponse $response): void
{
    test()->withUnencryptedCookie('laravel_maintenance', $response->getCookie('laravel_maintenance', false)->getValue());
}

function mntIsUp(): bool
{
    return ! app()->maintenanceMode()->active() && ! file_exists(storage_path('framework/maintenance.php'));
}

beforeEach(function (): void {
    $this->storage = sys_get_temp_dir().'/sk-maintenance-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->storage.'/framework/views');
    app()->useStoragePath($this->storage);

    // Both come from Bootstrap in a consumer app.
    app('router')->aliasMiddleware('role', RoleMiddleware::class);
    ApiExceptionHandler::register(new ExceptionConfiguration(app(ExceptionHandler::class)));

    $this->admin = mntUser('system_admin');
    $this->actingAs($this->admin);
});

afterEach(function (): void {
    app()->maintenanceMode()->deactivate();
    File::deleteDirectory($this->storage);
});

dataset('mnt drivers', ['file', 'cache']);

it('lets nobody but system_admin in', function (string $method): void {
    $this->withSession(['auth.password_confirmed_at' => time()]);

    $this->actingAs(mntUser('admin'));
    $this->json($method, MNT_URL)->assertForbidden();

    // The controller holds on its own when an override stub drops the role from the route.
    app('router')->aliasMiddleware('role', MntPassThrough::class);
    $this->json($method, MNT_URL)->assertForbidden();

    auth()->logout();
    $this->json($method, MNT_URL)->assertUnauthorized();

    expect(mntIsUp())->toBeTrue()->and(DB::table('activity_log')->count())->toBe(0);
})->with(['GET', 'POST', 'DELETE']);

it('asks for a recent password to close the site but not to open it', function (): void {
    $this->postJson(MNT_URL)->assertStatus(423);
    $this->withSession(['auth.password_confirmed_at' => time() - 100_000]);
    $this->postJson(MNT_URL)->assertStatus(423);
    expect(mntIsUp())->toBeTrue();

    mntKeepCookie(mntEnable()->assertOk());
    $this->withSession(['auth.password_confirmed_at' => 0]);

    $this->delete(MNT_URL)->assertOk();
    expect(mntIsUp())->toBeTrue();
});

it('stays shut while signed in as another user', function (string $method): void {
    config(['starter-kit.impersonation' => ['enabled' => true, 'roles' => ['system_admin']]]);
    // The provider attaches it on web requests only; its own method, not a copy.
    // The kernel comes first: it is what gives the router its `web` group.
    app(HttpKernel::class);
    $provider = app()->getProvider(StarterKitServiceProvider::class);
    (new ReflectionMethod($provider, 'attachImpersonationGuardMiddleware'))->invoke($provider, app('router'));

    $target = mntUser('admin');

    $this->actingAs($target)->withSession([
        'auth.password_confirmed_at' => time(),
        ImpersonationSession::IMPERSONATOR_ID => $this->admin->id,
        ImpersonationSession::IMPERSONATED_ID => $target->id,
        ImpersonationSession::IMPERSONATOR_FINGERPRINT => hash('sha256', $this->admin->getAuthPassword()),
    ]);

    // The message tells this refusal from the one for the role.
    $this->json($method, MNT_URL)->assertForbidden()->assertJsonPath('message', __(PreventDuringImpersonation::MESSAGE_KEY));

    expect(mntIsUp())->toBeTrue();
})->with(['POST', 'DELETE']);

it('closes the site for everyone but the browser that closed it, and opens it again', function (string $driver): void {
    config(['app.maintenance.driver' => $driver, 'app.maintenance.store' => 'array']);

    $this->get(MNT_URL)->assertOk()
        ->assertJsonPath('data', ['active' => false, 'bypass_url' => null, 'single_server' => $driver === 'file']);

    $response = mntEnable()->assertOk();
    $secret = mntSecret();
    $down = ['active' => true, 'bypass_url' => url($secret), 'single_server' => $driver === 'file'];

    $response->assertJsonPath('data', $down);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(strlen($secret))->toBe(16);

    // Signed in as the administrator, but without the cookie.
    $this->get(MNT_URL)->assertStatus(503)->assertHeader('Retry-After', '60')->assertHeader('Refresh', '60');
    $this->getJson(MNT_URL)->assertStatus(503);

    mntKeepCookie($response);
    $shown = $this->get(MNT_URL)->assertOk()->assertJsonPath('data', $down);
    expect($shown->headers->get('Cache-Control'))->toContain('no-store');

    $opened = $this->delete(MNT_URL)->assertOk()
        ->assertJsonPath('data', ['active' => false, 'bypass_url' => null, 'single_server' => $driver === 'file']);
    expect($opened->headers->get('Cache-Control'))->toContain('no-store')->and(mntIsUp())->toBeTrue();

    $this->unencryptedCookies = [];
    $this->get(MNT_URL)->assertOk();
})->with('mnt drivers');

it('does not log the requests it turns away as errors, but still logs a real 503', function (string $status): void {
    Route::get('mnt-abort', fn () => abort(503));
    Artisan::call('down', ['--with-secret' => true, '--status' => $status]);
    Log::spy();

    $this->getJson(MNT_URL)->assertStatus((int) $status);
    Log::shouldNotHaveReceived('error');

    PreventRequestsDuringMaintenance::except('mnt-abort');
    $this->getJson('mnt-abort')->assertStatus(503);
    Log::shouldHaveReceived('error')->once();
})->with(['503', '500']);

it('gives a link that lets another browser in until maintenance ends', function (): void {
    $link = mntEnable()->assertOk()->json('data.bypass_url');

    $this->get(MNT_URL)->assertStatus(503);
    mntKeepCookie($this->get($link)->assertRedirect());
    $this->get(MNT_URL)->assertOk();

    // The old cookie does not open the next maintenance.
    $this->delete(MNT_URL)->assertOk();
    Artisan::call('down', ['--with-secret' => true]);
    $this->get(MNT_URL)->assertStatus(503);
});

it('refuses to close a site that is already closed and keeps the first link', function (string $driver): void {
    config(['app.maintenance.driver' => $driver, 'app.maintenance.store' => 'array']);

    mntKeepCookie(mntEnable()->assertOk());
    $secret = mntSecret();

    mntEnable()->assertStatus(409)->assertJsonPath('message', __('sk-maintenance.errors.already_active'));

    expect(mntSecret())->toBe($secret)
        ->and(DB::table('activity_log')->where('event', 'enabled')->count())->toBe(1);
})->with('mnt drivers');

it('lets only one administrator close or open the site at a time', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::lock(MaintenanceState::LOCK_KEY, 600);
    $lock->get();

    mntEnable()->assertStatus(409)->assertJsonPath('message', __('sk-maintenance.errors.busy'));
    expect(mntIsUp())->toBeTrue();

    $lock->release();
    mntKeepCookie(mntEnable()->assertOk());
    $lock->get();

    $this->delete(MNT_URL, [], ['Accept' => 'application/json'])->assertStatus(409);
    expect(mntIsUp())->toBeFalse();

    $lock->release();
    $this->delete(MNT_URL)->assertOk();
});

it('takes the lock from the store that holds the maintenance state', function (): void {
    Sleep::fake(syncWithCarbon: true);
    config([
        'app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'shared',
        'cache.stores.shared' => ['driver' => 'array'],
    ]);
    Cache::store('shared')->lock(MaintenanceState::LOCK_KEY, 600)->get();

    mntEnable()->assertStatus(409)->assertJsonPath('message', __('sk-maintenance.errors.busy'));
});

it('still hands over the cookie when the lock cannot be released', function (): void {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->andReturnTrue();
    $lock->shouldReceive('release')->once()->andThrow(new RuntimeException('The cache is gone.'));
    Cache::extend('sk-broken-lock', fn () => Cache::repository(new class($lock) extends ArrayStore
    {
        public function __construct(private readonly Lock $broken)
        {
            parent::__construct();
        }

        public function lock($name, $seconds = 0, $owner = null)
        {
            return $name === MaintenanceState::LOCK_KEY ? $this->broken : parent::lock($name, $seconds, $owner);
        }
    }));
    config(['cache.stores.broken' => ['driver' => 'sk-broken-lock'], 'cache.default' => 'broken']);

    $response = mntEnable()->assertOk();

    expect($response->getCookie('laravel_maintenance', false))->not->toBeNull();
});

it('has no link when the site was closed without a secret', function (): void {
    Artisan::call('down');

    // Such a site is open only to paths the app excludes from maintenance.
    PreventRequestsDuringMaintenance::except('settings/maintenance');

    $this->get(MNT_URL)->assertOk()
        ->assertJsonPath('data', ['active' => true, 'bypass_url' => null, 'single_server' => true]);
});

it('answers opening an open site as a success and records nothing', function (): void {
    $this->deleteJson(MNT_URL)->assertOk()->assertJsonPath('data.active', false);

    expect(DB::table('activity_log')->count())->toBe(0);
});

it('records who closed and opened the site, without the secret', function (): void {
    mntKeepCookie(mntEnable()->assertOk());
    $secret = mntSecret();
    $this->delete(MNT_URL)->assertOk();

    $rows = DB::table('activity_log')->where('log_name', 'audit')->orderBy('id')->get();

    expect($rows->pluck('event')->all())->toBe(['enabled', 'disabled'])
        ->and($rows->pluck('causer_id')->unique()->all())->toBe([$this->admin->id])
        ->and((string) json_encode($rows))->not->toContain($secret);
});

it('leaves the site up when the audit row cannot be written', function (string $driver): void {
    config(['app.maintenance.driver' => $driver, 'app.maintenance.store' => 'array']);
    Schema::drop('activity_log');

    $response = mntEnable()->assertStatus(503)->assertJsonPath('message', __('sk-maintenance.errors.not_enabled'));

    expect(mntIsUp())->toBeTrue()->and($response->getCookie('laravel_maintenance', false))->toBeNull();
})->with('mnt drivers');

it('leaves the site up when the command cannot write', function (Closure $break): void {
    $break($this->storage.'/framework');

    mntEnable()->assertStatus(503)->assertJsonPath('message', __('sk-maintenance.errors.not_enabled'));

    expect(app()->maintenanceMode()->active())->toBeFalse()
        ->and(DB::table('activity_log')->count())->toBe(0);
})->with([
    'before the site is down' => [fn (string $path) => File::deleteDirectory($path)],
    // The second file fails: the site is down already.
    'after the site is down' => [fn (string $path) => File::makeDirectory($path.'/maintenance.php')],
]);

it('leaves the site up even when the up command fails while undoing', function (): void {
    Schema::drop('activity_log');
    app(Kernel::class)->registerCommand(new MntFailingUp);

    mntEnable()->assertStatus(503);

    expect(app()->maintenanceMode()->active())->toBeFalse();
});

it('says so when the maintenance store keeps nothing', function (): void {
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'nowhere', 'cache.stores.nowhere' => ['driver' => 'null']]);

    mntEnable()->assertStatus(503)->assertJsonPath('message', __('sk-maintenance.errors.not_enabled'));

    expect(DB::table('activity_log')->count())->toBe(0);
});

it('says so when the site cannot be opened', function (): void {
    mntKeepCookie(mntEnable()->assertOk());
    app(Kernel::class)->registerCommand(new MntFailingUp);

    $this->delete(MNT_URL, [], ['Accept' => 'application/json'])->assertStatus(503)
        ->assertJsonPath('message', __('sk-maintenance.errors.not_disabled'));

    expect(app()->maintenanceMode()->active())->toBeTrue()
        ->and(DB::table('activity_log')->where('event', 'disabled')->count())->toBe(0);
});

it('opens the site even when that cannot be recorded', function (): void {
    mntKeepCookie(mntEnable()->assertOk());
    Schema::drop('activity_log');

    $this->delete(MNT_URL)->assertOk()->assertJsonPath('data.active', false);

    expect(mntIsUp())->toBeTrue();
});
