<?php

/*
|--------------------------------------------------------------------------
| User impersonation — security rules 1-6, end to end
|--------------------------------------------------------------------------
|
| Each section locks one rule of plan-docs/2026-12-05-user-impersonation.md
| ("Güvenlik Kuralları") against the shipped vendor routes
| (src/routes/impersonation.php, mounted by the provider), the real `web`
| stack and the consumer's own App\Models\User:
|
|   1. disabled feature → start is a 404
|   2. actor must hold a configured role and must not already impersonate
|   3. target: not self, not system_admin, active, strictly lower rank
|   4. session switch: target authenticated, session id rotated, no remember
|      cookie, next request still authenticated (AuthenticateSession); leave
|      restores the actor, or logs out fully when the actor lost the right
|   5. sensitive routes (matched by NAME) are blocked while impersonating
|   6. one `audit` row per start / stop, causer + subject set, no secrets
|
| plus the EnsurePasswordNotExpired stub letting an impersonating session
| through.
|
| ── HARNESS ─────────────────────────────────────────────────────────────────
|
| The table is literally `users`: the controller, both actions and the
| middleware look the accounts up through App\Models\User::query(), so an
| own-table subclass would make every start a 404.
|
| Testbench syncs its kernel groups onto the router when the HTTP kernel is
| first resolved, dropping what the provider's booted() appended. The kernel is
| resolved first, then the provider's REAL attach methods run (reflection) and
| the group is asserted — without that rule 5 and the AuthenticateSession
| re-stamp check would pass or fail for the wrong reason.
|
| Rule 4-6 requests go through ImpBrowser on the FILE session driver: every
| request forgets the guards, the session store and the queued cookies, so a
| "next request" really reads the session from its cookie, the way a second
| PHP process does (PurgeOtherSessionsTest pattern). Rules 1-3 only need the
| authorization outcome and run in-process with actingAs().
|
| Helpers carry an `imp` prefix — Pest helpers are global for the process.
|
*/

use App\Enums\RoleEnum;
use App\Http\Middleware\EnsurePasswordNotExpired;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\Impersonation\Queries\CanImpersonateQuery;
use Lvntr\StarterKit\Http\Middleware\EnsureUserIsActive;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Tests\TestCase;
use Orchestra\Testbench\TestCase as Testbench;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(TestCase::class);

if (! enum_exists(RoleEnum::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Enums/RoleEnum.php';
}

if (! class_exists(User::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/User.php';
}

if (! class_exists(EnsurePasswordNotExpired::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Http/Middleware/EnsurePasswordNotExpired.php';
}

const IMP_PASSWORD = 'Valid-Password-1!';

/** Handler hits of the inline sensitive-route twins (rule 5). */
final class ImpHits
{
    /** @var list<string> */
    public static array $hits = [];
}

/**
 * One browser: keeps the session and remember-me cookies across requests and
 * starts every request from a clean process.
 */
final class ImpBrowser
{
    /** @var array<string, string> */
    public array $cookies = [];

    public function __construct(private readonly Testbench $test) {}

    public function get(string $uri, string $mode = 'html'): TestResponse
    {
        return $this->send('GET', $uri, [], $mode);
    }

    /** @param  array<string, mixed>  $data */
    public function post(string $uri, array $data = [], string $mode = 'html'): TestResponse
    {
        return $this->send('POST', $uri, $data, $mode);
    }

    /** @param  array<string, mixed>  $data */
    public function send(string $method, string $uri, array $data = [], string $mode = 'html'): TestResponse
    {
        app('auth')->forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        // The redirector captured the previous request's session store when
        // it was resolved; a stale one would swallow `->with()` flashes.
        app()->forgetInstance('redirect');
        app('cookie')->flushQueuedCookies();

        $encrypted = [];

        foreach ($this->cookies as $name => $value) {
            $encrypted[$name] = encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$value, false);
        }

        $server = match ($mode) {
            'json' => ['HTTP_ACCEPT' => 'application/json'],
            'inertia' => ['HTTP_ACCEPT' => 'text/html', 'HTTP_X_INERTIA' => 'true', 'HTTP_REFERER' => 'http://localhost/imp/whoami'],
            default => ['HTTP_ACCEPT' => 'text/html', 'HTTP_REFERER' => 'http://localhost/imp/whoami'],
        };

        $response = $this->test->call($method, $uri, $data, $encrypted, [], $server);

        foreach ($response->headers->getCookies() as $cookie) {
            $name = $cookie->getName();

            if (! in_array($name, [config('session.cookie'), impRecallerName()], true)) {
                continue;
            }

            if ($cookie->isCleared()) {
                unset($this->cookies[$name]);

                continue;
            }

            $this->cookies[$name] = (string) $response->getCookie($name)->getValue();
        }

        return $response;
    }

    public function sessionId(): ?string
    {
        return $this->cookies[config('session.cookie')] ?? null;
    }

    /** @return array{user: mixed, impersonator_id: mixed, impersonated_id: mixed, started_at: mixed} */
    public function state(): array
    {
        return $this->get('/imp/state')->assertOk()->json();
    }
}

function impRecallerName(): string
{
    return Auth::guard('web')->getRecallerName();
}

function impSessionDir(): string
{
    return sys_get_temp_dir().'/sk-impersonation-'.getmypid();
}

/** system_admin (1) > manager (3) > admin (5) > member (10). */
function impRoles(): void
{
    foreach (['system_admin' => 1, 'manager' => 3, 'admin' => 5, 'member' => 10] as $name => $order) {
        Role::query()->create(['name' => $name, 'guard_name' => 'web', 'sort_order' => $order]);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/** @param  list<string>  $roles */
function impUser(string $email, array $roles = [], string $status = 'active'): User
{
    $user = User::query()->create([
        'first_name' => ucfirst(strtok($email, '@')),
        'last_name' => 'Test',
        'email' => $email,
        'password' => IMP_PASSWORD,
        'status' => $status,
    ]);

    // `verified` sits on the start route; the shipped model is MustVerifyEmail.
    $user->forceFill(['email_verified_at' => now()])->save();

    if ($roles !== []) {
        $user->assignRole($roles);
    }

    return $user->refresh();
}

function impEnable(array $roles = ['system_admin']): void
{
    config([
        'starter-kit.impersonation.enabled' => true,
        'starter-kit.impersonation.roles' => $roles,
    ]);
}

/** @return Collection<int, object> */
function impAuditRows(?string $event = null)
{
    return DB::table('activity_log')
        ->where('log_name', 'audit')
        ->when($event !== null, fn ($q) => $q->where('event', $event))
        ->get();
}

/** The provider's real attach methods — the wiring under test, not a copy. */
function impAttachWebStack(): void
{
    app(HttpKernel::class);

    $provider = app()->getProvider(StarterKitServiceProvider::class);

    foreach (['attachActiveUserMiddleware', 'attachSessionAuthenticationMiddleware', 'attachImpersonationGuardMiddleware'] as $method) {
        (new ReflectionMethod($provider, $method))->invoke($provider, app('router'));
    }

    expect(Route::getMiddlewareGroups()['web'])
        ->toContain(EnsureUserIsActive::class)
        ->toContain(AuthenticateSession::class)
        ->toContain(PreventDuringImpersonation::class);
}

/**
 * The deny-list route names of security rule 5, written out by hand (the
 * plan's list, not the BLOCKED_ROUTES constant — iterating the constant would
 * be tautological, and its wildcards are not route names).
 *
 * @return array<string, array{0: string, 1: string}> name => [method, uri]
 */
function impSensitiveRoutes(): array
{
    return [
        'user-password.update' => ['PUT', '/imp-twin/user/password'],
        'user-profile-information.update' => ['PUT', '/imp-twin/user/profile-information'],
        'two-factor.enable' => ['POST', '/imp-twin/user/two-factor-authentication'],
        'two-factor.confirm' => ['POST', '/imp-twin/user/confirmed-two-factor-authentication'],
        'two-factor.disable' => ['DELETE', '/imp-twin/user/two-factor-authentication'],
        'two-factor.qr-code' => ['GET', '/imp-twin/user/two-factor-qr-code'],
        'two-factor.secret-key' => ['GET', '/imp-twin/user/two-factor-secret-key'],
        'two-factor.recovery-codes' => ['GET', '/imp-twin/user/two-factor-recovery-codes'],
        'two-factor.regenerate-recovery-codes' => ['POST', '/imp-twin/user/two-factor-recovery-codes'],
        'password.confirm' => ['GET', '/imp-twin/user/confirm-password'],
        'password.confirmation' => ['GET', '/imp-twin/user/confirmed-password-status'],
        'password.confirm.store' => ['POST', '/imp-twin/user/confirm-password'],
        'passkey.store' => ['POST', '/imp-twin/user/passkeys'],
        'browser-sessions.destroy' => ['DELETE', '/imp-twin/profile/sessions'],
        'api-tokens.store' => ['POST', '/imp-twin/api-tokens'],
        'api-tokens.destroy' => ['DELETE', '/imp-twin/api-tokens/1'],
        'api-clients.store' => ['POST', '/imp-twin/api-clients'],
        'api-clients.update' => ['PUT', '/imp-twin/api-clients/1'],
        'api-clients.destroy' => ['DELETE', '/imp-twin/api-clients/1'],
        'settings.webhooks.add' => ['POST', '/imp-twin/settings/webhooks'],
        'settings.webhooks.save' => ['PUT', '/imp-twin/settings/webhooks/1'],
        'settings.webhooks.remove' => ['DELETE', '/imp-twin/settings/webhooks/1'],
        'settings.webhooks.secret' => ['POST', '/imp-twin/settings/webhooks/1/secret'],
        'settings.webhooks.test' => ['POST', '/imp-twin/settings/webhooks/1/test'],
        'settings.webhooks.deliveries.retry' => ['POST', '/imp-twin/settings/webhooks/deliveries/1/retry'],
        'settings.failed-jobs.retry-all' => ['POST', '/imp-twin/settings/failed-jobs/retry-all'],
        'settings.failed-jobs.flush' => ['DELETE', '/imp-twin/settings/failed-jobs'],
        'settings.failed-jobs.retry' => ['POST', '/imp-twin/settings/failed-jobs/1/retry'],
        'settings.failed-jobs.remove' => ['DELETE', '/imp-twin/settings/failed-jobs/1'],
        'settings.backups.start' => ['POST', '/imp-twin/settings/backups'],
        'settings.backups.download' => ['GET', '/imp-twin/settings/backups/1/download'],
        'settings.backups.remove' => ['DELETE', '/imp-twin/settings/backups/1'],
        'settings.maintenance.enable' => ['POST', '/imp-twin/settings/maintenance'],
        'settings.maintenance.disable' => ['DELETE', '/imp-twin/settings/maintenance'],
        'datatable-views.share' => ['PATCH', '/imp-twin/datatable-views/users/1'],
        'passport.authorizations.authorize' => ['GET', '/imp-twin/oauth/authorize'],
        'passport.authorizations.approve' => ['POST', '/imp-twin/oauth/authorize'],
        'passport.device.authorizations.approve' => ['POST', '/imp-twin/oauth/device/authorize'],
        'passport.personal.tokens.store' => ['POST', '/imp-twin/oauth/personal-access-tokens'],
        'passport.clients.store' => ['POST', '/imp-twin/oauth/clients'],
        'passport.token.refresh' => ['POST', '/imp-twin/oauth/token/refresh'],
    ];
}

/** A browser signed in as `$user` (SessionGuard::login() stamps the hash). */
function impSignedIn(Testbench $test, User $user, bool $remember = false): ImpBrowser
{
    $browser = new ImpBrowser($test);
    $browser->get('/imp/login/'.$user->getKey().($remember ? '?remember=1' : ''))->assertOk();
    expect($browser->state()['user'])->toBe($user->getKey());

    return $browser;
}

/** A browser that signed in as `$actor` and started impersonating `$target`. */
function impImpersonating(Testbench $test, User $actor, User $target, bool $remember = false): ImpBrowser
{
    $browser = impSignedIn($test, $actor, $remember);
    $browser->post('/impersonation/'.$target->getKey())->assertRedirect();
    expect($browser->state()['user'])->toBe($target->getKey());

    return $browser;
}

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    config(['auth.providers.users.model' => User::class]);
    config(['queue.default' => 'sync']);

    // Impersonation off unless a test enables it — the shipped default.
    config(['starter-kit.impersonation' => ['enabled' => false, 'roles' => ['system_admin']]]);
    // Off by default, where the route answers 404 before the guard is reached.
    config(['starter-kit.passport.cookie_refresh' => true]);

    // spatie/laravel-permission is not auto-discovered by Testbench.
    config(['permission' => require dirname(__DIR__, 3).'/vendor/spatie/laravel-permission/config/permission.php']);
    config(['permission.teams' => false]);
    app()->forgetInstance(PermissionRegistrar::class);

    // Package-discovered in a consumer app; the controller's success path
    // (Inertia::location) needs its Request::inertia() macro.
    app()->register(InertiaServiceProvider::class);

    File::ensureDirectoryExists(impSessionDir());
    config(['session.driver' => 'file', 'session.files' => impSessionDir()]);

    // Mirrors stubs/database/migrations/0001_01_01_000000_create_users_table.php
    // + the password_changed_at / timezone add-on migrations.
    Schema::create('users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('first_name');
        $table->string('last_name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->text('two_factor_secret')->nullable();
        $table->text('two_factor_recovery_codes')->nullable();
        $table->timestamp('two_factor_confirmed_at')->nullable();
        $table->rememberToken();
        $table->string('status')->default('active');
        $table->timestamp('last_login_at')->nullable();
        $table->string('last_login_ip')->nullable();
        $table->timestamp('password_changed_at')->nullable();
        $table->string('timezone', 64)->nullable();
        $table->softDeletes();
        $table->timestamps();
    });

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable()->index();
        $table->text('description');
        $table->nullableUuidMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableUuidMorphs('causer', 'causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });

    Schema::create('permissions', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
        $table->unique(['name', 'guard_name']);
    });

    // sort_order: the kit's roles table carries it; the rank rule reads it.
    Schema::create('roles', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->unsignedInteger('sort_order')->default(999);
        $table->timestamps();
        $table->unique(['name', 'guard_name']);
    });

    Schema::create('role_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('permission_id');
        $table->unsignedBigInteger('role_id');
        $table->primary(['permission_id', 'role_id']);
    });

    Schema::create('model_has_roles', function (Blueprint $table): void {
        $table->unsignedBigInteger('role_id');
        $table->string('model_type');
        $table->uuid('model_id');
        $table->primary(['role_id', 'model_id', 'model_type']);
    });

    Schema::create('model_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('permission_id');
        $table->string('model_type');
        $table->uuid('model_id');
        $table->primary(['permission_id', 'model_id', 'model_type']);
    });

    impRoles();
    impAttachWebStack();

    ImpHits::$hits = [];

    Route::get('/login', fn () => 'login page')->name('login');
    Route::get('/password-expired', fn () => 'password-expired page')->name('password.expired');

    Route::middleware('web')->group(function (): void {
        Route::get('/imp/login/{id}', function (Request $request, string $id) {
            Auth::guard('web')->login(User::query()->findOrFail($id), $request->boolean('remember'));

            return 'signed-in';
        });

        Route::get('/imp/state', fn (Request $request) => response()->json([
            'user' => Auth::id(),
            'impersonator_id' => $request->session()->get(ImpersonationSession::IMPERSONATOR_ID),
            'impersonated_id' => $request->session()->get(ImpersonationSession::IMPERSONATED_ID),
            'started_at' => $request->session()->get(ImpersonationSession::STARTED_AT),
        ]));

        Route::get('/imp/whoami', fn () => Auth::check() ? 'user:'.Auth::id() : 'guest');

        Route::get('/imp/flash', fn (Request $request) => (string) $request->session()->get('error', ''));

        Route::middleware(['auth', EnsurePasswordNotExpired::class])
            ->get('/imp/guarded', fn () => 'guarded-ok');

        Route::middleware('auth')->group(function (): void {
            foreach (impSensitiveRoutes() as $name => [$method, $uri]) {
                Route::match([$method], $uri, function () use ($name) {
                    ImpHits::$hits[] = $name;

                    return response()->json(['ran' => $name]);
                })->name($name);
            }

            Route::put('/imp-twin/users/{user}', function (string $user) {
                ImpHits::$hits[] = 'users.update:'.$user;

                return response()->json(['ran' => 'users.update']);
            })->name('users.update');
        });
    });

    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    File::deleteDirectory(impSessionDir());
});

// ──────────────────────────────────────────────────────────────────────────────
// Rule 1 — disabled feature → 404
// ──────────────────────────────────────────────────────────────────────────────

it('answers 404 on start while the feature is disabled', function (mixed $enabled, string $mode): void {
    config(['starter-kit.impersonation.enabled' => $enabled]);

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $this->actingAs($root);

    $response = $mode === 'json'
        ? $this->postJson('/impersonation/'.$member->getKey())
        : $this->post('/impersonation/'.$member->getKey());

    $response->assertNotFound();

    expect(Auth::id())->toBe($root->getKey())
        ->and(session()->has(ImpersonationSession::IMPERSONATOR_ID))->toBeFalse()
        ->and(impAuditRows())->toHaveCount(0);
})->with([
    'default false' => [false],
    'string "false"' => ['false'],
    'typo' => ['ture'],
    'string "off"' => ['off'],
])->with(['json', 'html']);

it('reads off, no and typos from the env flag as disabled', function (string $raw, bool $expected): void {
    putenv('STARTER_KIT_IMPERSONATION_ENABLED='.$raw);
    $_ENV['STARTER_KIT_IMPERSONATION_ENABLED'] = $_SERVER['STARTER_KIT_IMPERSONATION_ENABLED'] = $raw;

    try {
        $config = require dirname(__DIR__, 3).'/config/starter-kit.php';
        expect($config['impersonation']['enabled'])->toBe($expected);
    } finally {
        putenv('STARTER_KIT_IMPERSONATION_ENABLED');
        unset($_ENV['STARTER_KIT_IMPERSONATION_ENABLED'], $_SERVER['STARTER_KIT_IMPERSONATION_ENABLED']);
    }
})->with([
    'off' => ['off', false],
    'no' => ['no', false],
    'typo' => ['ture', false],
    'true' => ['true', true],
    '1' => ['1', true],
]);

it('uses the shipped default (off) when the published config has no impersonation block', function (): void {
    config(['starter-kit.impersonation' => null]);

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $this->actingAs($root)->postJson('/impersonation/'.$member->getKey())->assertNotFound();

    expect(impAuditRows())->toHaveCount(0);
});

// ──────────────────────────────────────────────────────────────────────────────
// Rule 2 — actor role, no nesting
// ──────────────────────────────────────────────────────────────────────────────

it('denies an actor that holds none of the configured roles', function (array $actorRoles, array $configured): void {
    impEnable($configured);

    $actor = impUser('actor@x.test', $actorRoles);
    $member = impUser('member@x.test', ['member']);

    $this->actingAs($actor)
        ->postJson('/impersonation/'.$member->getKey())
        ->assertForbidden()
        ->assertJsonPath('message', __(CanImpersonateQuery::DENIED_ROLE));

    expect(__(CanImpersonateQuery::DENIED_ROLE))->not->toBe(CanImpersonateQuery::DENIED_ROLE)
        ->and(Auth::id())->toBe($actor->getKey())
        ->and(session()->has(ImpersonationSession::IMPERSONATOR_ID))->toBeFalse()
        ->and(impAuditRows())->toHaveCount(0);
})->with([
    'admin under the default roles' => [['admin'], ['system_admin']],
    'role-less actor' => [[], ['system_admin', 'admin']],
    'empty roles list locks out even system_admin' => [['system_admin'], []],
]);

it('blocks a nested start while impersonating, over HTTP', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    $other = impUser('other@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    $browser->post('/impersonation/'.$other->getKey(), [], 'json')
        ->assertForbidden()
        ->assertJsonPath('message', __(PreventDuringImpersonation::MESSAGE_KEY));

    expect($browser->state())->toMatchArray([
        'user' => $member->getKey(),
        'impersonator_id' => $root->getKey(),
        'impersonated_id' => $member->getKey(),
    ])->and(impAuditRows('impersonation.start'))->toHaveCount(1);
});

it('refuses a nested start at the rule source, even for a session that slipped past the route block', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $this->actingAs($root);
    session()->put(ImpersonationSession::IMPERSONATOR_ID, $root->getKey());

    $query = app(CanImpersonateQuery::class);

    expect($query->reason($root, $member))->toBe(CanImpersonateQuery::DENIED_NESTED)
        ->and($query->canStart($root))->toBeFalse();
});

// ──────────────────────────────────────────────────────────────────────────────
// Rule 3 — target rules
// ──────────────────────────────────────────────────────────────────────────────

it('denies an admin actor each forbidden target with the right reason', function (string $case, string $reason): void {
    impEnable(['system_admin', 'admin']);

    $actor = impUser('actor@x.test', ['admin']);

    $target = match ($case) {
        'self' => $actor,
        'equal rank' => impUser('peer@x.test', ['admin']),
        'higher rank' => impUser('manager@x.test', ['manager']),
        'one equal-rank role among lower ones' => impUser('mixed@x.test', ['member', 'admin']),
        'inactive lower-rank target' => impUser('inactive@x.test', ['member'], 'inactive'),
        'banned lower-rank target' => impUser('banned@x.test', ['member'], 'banned'),
    };

    $this->actingAs($actor)
        ->postJson('/impersonation/'.$target->getKey())
        ->assertForbidden()
        ->assertJsonPath('message', __($reason));

    expect(__($reason))->not->toBe($reason)
        ->and(Auth::id())->toBe($actor->getKey())
        ->and(session()->has(ImpersonationSession::IMPERSONATOR_ID))->toBeFalse()
        ->and(impAuditRows())->toHaveCount(0);
})->with([
    ['self', CanImpersonateQuery::DENIED_SELF],
    ['equal rank', CanImpersonateQuery::DENIED_RANK],
    ['higher rank', CanImpersonateQuery::DENIED_RANK],
    ['one equal-rank role among lower ones', CanImpersonateQuery::DENIED_RANK],
    ['inactive lower-rank target', CanImpersonateQuery::DENIED_INACTIVE],
    ['banned lower-rank target', CanImpersonateQuery::DENIED_INACTIVE],
]);

it('denies a system_admin actor another system_admin target', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $otherRoot = impUser('root2@x.test', ['system_admin']);

    $this->actingAs($root)
        ->postJson('/impersonation/'.$otherRoot->getKey())
        ->assertForbidden()
        ->assertJsonPath('message', __(CanImpersonateQuery::DENIED_SYSTEM_ADMIN));

    expect(Auth::id())->toBe($root->getKey())
        ->and(impAuditRows())->toHaveCount(0);
});

it('denies a target that also holds system_admin next to a low role', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $hidden = impUser('hidden@x.test', ['member', 'system_admin']);

    $this->actingAs($root)
        ->postJson('/impersonation/'.$hidden->getKey())
        ->assertForbidden()
        ->assertJsonPath('message', __(CanImpersonateQuery::DENIED_SYSTEM_ADMIN));
});

it('treats a soft-deleted target as missing over HTTP and as inactive at the rule source', function (): void {
    impEnable(['system_admin', 'admin']);

    $actor = impUser('actor@x.test', ['admin']);
    $gone = impUser('gone@x.test', ['member']);
    $gone->delete();

    $this->actingAs($actor)->postJson('/impersonation/'.$gone->getKey())->assertNotFound();

    $trashed = User::query()->withTrashed()->findOrFail($gone->getKey());

    expect(app(CanImpersonateQuery::class)->reason($actor, $trashed))->toBe(CanImpersonateQuery::DENIED_INACTIVE)
        ->and(impAuditRows())->toHaveCount(0);
});

it('lets an admin actor impersonate a strictly lower-ranked target', function (): void {
    impEnable(['system_admin', 'admin']);

    $actor = impUser('actor@x.test', ['admin']);
    $member = impUser('member@x.test', ['member']);

    $this->actingAs($actor)
        ->postJson('/impersonation/'.$member->getKey())
        ->assertOk()
        ->assertJsonStructure(['data' => ['redirect']]);

    expect(Auth::id())->toBe($member->getKey())
        ->and(session()->get(ImpersonationSession::IMPERSONATOR_ID))->toBe($actor->getKey());
});

it('lets a system_admin actor impersonate any non-system_admin target', function (array $targetRoles): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $target = impUser('target@x.test', $targetRoles);

    $this->actingAs($root)
        ->postJson('/impersonation/'.$target->getKey())
        ->assertOk();

    expect(Auth::id())->toBe($target->getKey())
        ->and(session()->get(ImpersonationSession::IMPERSONATOR_ID))->toBe($root->getKey())
        ->and(session()->get(ImpersonationSession::IMPERSONATED_ID))->toBe($target->getKey());
})->with([
    'manager (rank 3)' => [['manager']],
    'admin (rank 5)' => [['admin']],
    'member (rank 10)' => [['member']],
    'role-less' => [[]],
]);

// ──────────────────────────────────────────────────────────────────────────────
// Rule 4 — session switch and leave
// ──────────────────────────────────────────────────────────────────────────────

it('switches the session to the target with a rotated id and no remember cookie', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    // The operator signed in with "remember me" — their own recaller cookie
    // must neither be replaced nor cloned for the target.
    $browser = impSignedIn($this, $root, remember: true);
    $before = $browser->sessionId();
    $actorRecaller = $browser->cookies[impRecallerName()] ?? null;
    $memberToken = $member->fresh()->getRememberToken();

    expect($before)->not->toBeNull()->and($actorRecaller)->not->toBeNull();

    $response = $browser->post('/impersonation/'.$member->getKey())->assertRedirect();

    $setCookies = array_map(fn ($c) => $c->getName(), $response->headers->getCookies());

    expect($setCookies)->not->toContain(impRecallerName())
        ->and($browser->sessionId())->not->toBe($before)
        ->and($browser->cookies[impRecallerName()])->toBe($actorRecaller)
        ->and($member->fresh()->getRememberToken())->toBe($memberToken);

    // The next request is a fresh process: it authenticates from the session
    // cookie, through AuthenticateSession (attached and asserted in beforeEach).
    $state = $browser->state();

    expect($state['user'])->toBe($member->getKey())
        ->and($state['impersonator_id'])->toBe($root->getKey())
        ->and($state['impersonated_id'])->toBe($member->getKey())
        ->and($state['started_at'])->toBeInt();

    $browser->get('/imp/whoami')->assertSee('user:'.$member->getKey());

    // The pre-switch session id is dead: replaying it is not the target.
    $replay = new ImpBrowser($this);
    $replay->cookies[config('session.cookie')] = $before;
    expect($replay->state()['user'])->toBeNull();
});

it('keeps AuthenticateSession live during impersonation (control: a target password change logs the session out)', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    // Without a target-hash stamp and a running middleware this would stay
    // authenticated; it proves the "next request authenticated" above is a
    // real AuthenticateSession pass, not a skipped check.
    DB::table('users')->where('id', $member->getKey())->update(['password' => Hash::make('Another-Password-2!')]);

    // AuthenticateSession logs the session out and answers with the login
    // redirect; the request after it is a guest.
    $browser->get('/imp/whoami')->assertRedirect('/login');

    expect($browser->state()['user'])->toBeNull();
});

it('leave restores the actor, clears the keys and rotates the session id', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);
    $during = $browser->sessionId();

    $browser->post('/impersonation/leave')->assertRedirect();

    expect($browser->sessionId())->not->toBe($during)
        ->and($browser->state())->toBe([
            'user' => $root->getKey(),
            'impersonator_id' => null,
            'impersonated_id' => null,
            'started_at' => null,
        ]);

    $browser->get('/imp/whoami')->assertSee('user:'.$root->getKey());
});

it('leave answers JSON clients with the redirect envelope', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    $browser->post('/impersonation/leave', [], 'json')
        ->assertOk()
        ->assertJsonStructure(['data' => ['redirect']]);

    expect($browser->state()['user'])->toBe($root->getKey());
});

it('leave stays reachable after the feature is switched off mid-session', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    config(['starter-kit.impersonation.enabled' => false]);

    $browser->post('/impersonation/leave')->assertRedirect();

    expect($browser->state()['user'])->toBe($root->getKey());
});

it('logs out completely on leave when the impersonator lost the right', function (string $how): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    // A non-empty token: logout() would cycle it, logoutCurrentDevice() must not.
    $member->forceFill(['remember_token' => 'member-remember-token-value'])->save();

    $browser = impImpersonating($this, $root, $member);
    $memberToken = $member->fresh()->getRememberToken();

    expect($memberToken)->toBe('member-remember-token-value');

    match ($how) {
        'soft-deleted' => $root->delete(),
        'hard-deleted' => DB::table('users')->where('id', $root->getKey())->delete(),
        'inactive' => DB::table('users')->where('id', $root->getKey())->update(['status' => 'inactive']),
    };

    $browser->post('/impersonation/leave')->assertRedirect('/login');

    expect($browser->state())->toBe([
        'user' => null,
        'impersonator_id' => null,
        'impersonated_id' => null,
        'started_at' => null,
    ])->and($member->fresh()->getRememberToken())->toBe($memberToken)
        ->and(impAuditRows('impersonation.stop'))->toHaveCount(1);
})->with(['soft-deleted', 'hard-deleted', 'inactive']);

it('ends the impersonation once the target outranks or out-permits the operator', function (Closure $promote): void {
    impEnable(['system_admin', 'admin']);
    $operator = impUser('operator@imp.test', ['admin']);
    $target = impUser('target@imp.test', ['member']);

    $browser = impImpersonating($this, $operator, $target);
    $browser->get('/imp/guarded')->assertOk();

    $promote($target);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $browser->send('PUT', '/imp-twin/users/1', [], 'json')->assertUnauthorized();

    expect(ImpHits::$hits)->toBe([])
        ->and($browser->state()['user'])->toBe($operator->getKey())
        ->and(impAuditRows('impersonation.stop'))->toHaveCount(1);
})->with([
    'system_admin' => [fn (User $target) => $target->syncRoles(['system_admin'])],
    'a stronger rank' => [fn (User $target) => $target->syncRoles(['manager'])],
    'a permission the operator lacks' => [function (User $target): void {
        Role::findByName('member', 'web')->givePermissionTo(Permission::findOrCreate('roles.create', 'web'));
    }],
]);

it('refuses to start on a target who holds a permission the operator lacks', function (): void {
    impEnable(['system_admin', 'admin']);
    $operator = impUser('operator@imp.test', ['admin']);
    $target = impUser('target@imp.test', ['member']);
    Role::findByName('member', 'web')->givePermissionTo(Permission::findOrCreate('roles.create', 'web'));

    impSignedIn($this, $operator)->send('POST', '/impersonation/'.$target->getKey(), [], 'json')->assertForbidden();
});

it('ends the impersonation on the NEXT request once the impersonator is deactivated, without running it', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    DB::table('users')->where('id', $root->getKey())->update(['status' => 'banned']);

    $browser->get('/imp/whoami')->assertRedirect('/login');

    expect($browser->state()['user'])->toBeNull()
        ->and(impAuditRows('impersonation.stop'))->toHaveCount(1);
});

it('ends the impersonation once the impersonator\'s password changes elsewhere, and leave does not restore them', function (string $when): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    // A reset (or "log out other devices", which rehashes) from another browser.
    DB::table('users')->where('id', $root->getKey())->update(['password' => Hash::make('rotated-elsewhere')]);

    $when === 'next request'
        ? $browser->get('/imp/whoami')->assertRedirect('/login')
        : $browser->post('/impersonation/leave')->assertRedirect('/login');

    expect($browser->state()['user'])->toBeNull()
        ->and(impAuditRows('impersonation.stop'))->toHaveCount(1);
})->with(['next request', 'leave']);

it('leave answers 403 when the session is not impersonating', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);

    $browser = impSignedIn($this, $root);

    $browser->post('/impersonation/leave', [], 'json')->assertForbidden();

    expect($browser->state()['user'])->toBe($root->getKey())
        ->and(impAuditRows())->toHaveCount(0);
});

// ──────────────────────────────────────────────────────────────────────────────
// Rule 5 — sensitive routes blocked while impersonating
// ──────────────────────────────────────────────────────────────────────────────

it('blocks each sensitive route for JSON clients while impersonating', function (string $name): void {
    impEnable();

    [$method, $uri] = impSensitiveRoutes()[$name];

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    $browser->send($method, $uri, [], 'json')
        ->assertForbidden()
        ->assertJsonPath('message', __(PreventDuringImpersonation::MESSAGE_KEY));

    expect(ImpHits::$hits)->toBe([])
        ->and($browser->state()['user'])->toBe($member->getKey());
})->with(array_keys(impSensitiveRoutes()));

it('redirects each sensitive route back with a flash for Inertia clients while impersonating', function (string $name): void {
    impEnable();

    [$method, $uri] = impSensitiveRoutes()[$name];

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    $response = $browser->send($method, $uri, [], 'inertia');

    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('http://localhost/imp/whoami')
        ->and(ImpHits::$hits)->toBe([]);

    $browser->get('/imp/flash')->assertSee(__(PreventDuringImpersonation::MESSAGE_KEY));
})->with(array_keys(impSensitiveRoutes()));

it('lets each sensitive route through when not impersonating', function (string $name): void {
    [$method, $uri] = impSensitiveRoutes()[$name];

    $member = impUser('member@x.test', ['member']);

    $browser = impSignedIn($this, $member);

    $browser->send($method, $uri, [], 'json')
        ->assertOk()
        ->assertJsonPath('ran', $name);

    expect(ImpHits::$hits)->toBe([$name]);
})->with(array_keys(impSensitiveRoutes()));

it('blocks users.update on the impersonated account itself but not on another user', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    $other = impUser('other@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    $browser->send('PUT', '/imp-twin/users/'.$member->getKey(), ['password' => 'x'], 'json')->assertForbidden();
    $browser->send('PUT', '/imp-twin/users/'.$other->getKey(), [], 'json')->assertOk();

    expect(ImpHits::$hits)->toBe(['users.update:'.$other->getKey()]);
});

it('leaves ordinary routes alone while impersonating', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    $browser->get('/imp/whoami')->assertOk()->assertSee('user:'.$member->getKey());
});

// ──────────────────────────────────────────────────────────────────────────────
// Rule 6 — audit
// ──────────────────────────────────────────────────────────────────────────────

it('writes exactly one audit row per start and per stop, with causer, subject and no secrets', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    $member->forceFill(['remember_token' => 'member-remember-token-value'])->save();

    $browser = impSignedIn($this, $root);
    $sessionBefore = $browser->sessionId();

    $browser->post('/impersonation/'.$member->getKey())->assertRedirect();

    $starts = impAuditRows('impersonation.start');
    expect($starts)->toHaveCount(1)
        ->and(impAuditRows())->toHaveCount(1);

    $start = $starts->first();

    expect($start->causer_type)->toBe((new User)->getMorphClass())
        ->and($start->causer_id)->toBe($root->getKey())
        ->and($start->subject_type)->toBe((new User)->getMorphClass())
        ->and($start->subject_id)->toBe($member->getKey())
        ->and(array_keys(json_decode($start->properties, true)))->toEqualCanonicalizing(['ip', 'user_agent']);

    $sessionDuring = $browser->sessionId();

    $browser->post('/impersonation/leave')->assertRedirect();

    $stops = impAuditRows('impersonation.stop');
    expect($stops)->toHaveCount(1)
        ->and(impAuditRows())->toHaveCount(2)
        ->and(impAuditRows('impersonation.start'))->toHaveCount(1);

    $stop = $stops->first();

    expect($stop->causer_id)->toBe($root->getKey())
        ->and($stop->subject_id)->toBe($member->getKey())
        ->and(array_keys(json_decode($stop->properties, true)))->toEqualCanonicalizing(['ip', 'user_agent']);

    $secrets = array_filter([
        $root->fresh()->password,
        $member->fresh()->password,
        IMP_PASSWORD,
        'member-remember-token-value',
        $sessionBefore,
        $sessionDuring,
        $browser->sessionId(),
    ]);

    foreach ([$start, $stop] as $row) {
        $serialized = json_encode($row);

        foreach ($secrets as $secret) {
            expect(str_contains($serialized, (string) $secret))->toBeFalse();
        }
    }
});

it('attributes the stop of a full logout to the (soft-deleted) impersonator and the target', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    $browser = impImpersonating($this, $root, $member);

    $root->delete();

    $browser->post('/impersonation/leave')->assertRedirect('/login');

    $stops = impAuditRows('impersonation.stop');

    expect($stops)->toHaveCount(1)
        ->and($stops->first()->causer_id)->toBe($root->getKey())
        ->and($stops->first()->subject_id)->toBe($member->getKey());
});

it('writes no audit row for a denied start', function (): void {
    impEnable(['system_admin', 'admin']);

    $actor = impUser('actor@x.test', ['admin']);
    $peer = impUser('peer@x.test', ['admin']);

    $browser = impSignedIn($this, $actor);

    $browser->post('/impersonation/'.$peer->getKey(), [], 'json')->assertForbidden();
    $browser->post('/impersonation/'.$peer->getKey())->assertStatus(303);

    // The flash lives for exactly one following request — read it first.
    $browser->get('/imp/flash')->assertSee(__(CanImpersonateQuery::DENIED_RANK));

    $state = $browser->state();

    expect(impAuditRows())->toHaveCount(0)
        ->and($state['user'])->toBe($actor->getKey())
        ->and($state['impersonator_id'])->toBeNull();
});

// ──────────────────────────────────────────────────────────────────────────────
// EnsurePasswordNotExpired (consumer stub) during impersonation
// ──────────────────────────────────────────────────────────────────────────────

it('lets an impersonating session past an expired target password, and still redirects the target itself', function (): void {
    impEnable();
    config(['starter-kit.password_policy.expiry_days' => 90]);

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    $member->forceFill(['password_changed_at' => now()->subYear()])->save();

    // Control: the target signed in on its own is sent to the expiry screen.
    impSignedIn($this, $member)->get('/imp/guarded')->assertRedirect(route('password.expired'));

    $browser = impImpersonating($this, $root, $member);

    $browser->get('/imp/guarded')->assertOk()->assertSee('guarded-ok');
});

it('does not let an operator with an expired password start an impersonation', function (): void {
    impEnable();
    config(['starter-kit.password_policy.expiry_days' => 90]);

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    $root->forceFill(['password_changed_at' => now()->subYear()])->save();

    $browser = impSignedIn($this, $root);
    $browser->post('/impersonation/'.$member->getKey())->assertRedirect(route('password.expired'));

    expect($browser->state()['user'])->toBe($root->getKey())
        ->and(impAuditRows('impersonation.start'))->toHaveCount(0);
});

it('ends the impersonation once the operator loses the role that allowed it', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    $browser = impImpersonating($this, $root, $member);

    $root->syncRoles(['member']);

    $browser->get('/imp/whoami')->assertRedirect('/login');

    expect($browser->state()['impersonator_id'])->toBeNull()
        ->and($browser->state()['user'])->toBe($root->getKey())
        ->and(impAuditRows('impersonation.stop'))->toHaveCount(1);
});

it('audits the stop and restores the operator when the target is deactivated', function (): void {
    impEnable();

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);
    $browser = impImpersonating($this, $root, $member);

    DB::table('users')->where('id', $member->getKey())->update(['status' => 'inactive']);

    $browser->get('/imp/whoami')->assertRedirect('/login');

    expect($browser->state()['user'])->toBe($root->getKey())
        ->and($browser->state()['impersonator_id'])->toBeNull()
        ->and(impAuditRows('impersonation.stop'))->toHaveCount(1);
});

it('names the operator on every activity row written while impersonating', function (): void {
    impEnable();
    Route::middleware('web')->get('/imp/write', function () {
        activity('audit')->event('probe')->log('probe');

        return 'ok';
    });

    $root = impUser('root@x.test', ['system_admin']);
    $member = impUser('member@x.test', ['member']);

    impImpersonating($this, $root, $member)->get('/imp/write')->assertOk();

    $row = impAuditRows('probe')->sole();

    expect($row->causer_id)->toBe($member->getKey())
        ->and(json_decode($row->properties, true)['impersonator_id'])->toBe($root->getKey());
});
