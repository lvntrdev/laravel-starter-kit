<?php

/*
|--------------------------------------------------------------------------
| Password reset → credential revocation
|--------------------------------------------------------------------------
|
| A password reset is universally read as "whatever the old password bought is
| gone". Nothing in Laravel, Fortify or Passport makes that true: a bearer
| token is bound to a client and a user, never to a password, and a database
| session is bound to a cookie. So before this listener existed, the user who
| reset their password BECAUSE they believed they were compromised changed
| nothing for the attacker — the stolen token kept authenticating for the rest
| of its lifetime (the kit's own defaults: 14 days for a refresh token, 30 for
| a personal access token) and the attacker's browser session kept working
| until the session lifetime ran out.
|
| What is locked here:
|
|   1. The reset drops the WHOLE credential surface: access token, the refresh
|      token bound to it, the unredeemed authorization and device codes that
|      could still be exchanged for a new token, and the account's database
|      session rows.
|   2. It is STATUS-INDEPENDENT. The account is active before the reset and
|      active after it, and `enforce_active_status` is off — the two conditions
|      under which RevokeUserAccessAction::execute() deliberately does nothing.
|      Routing the reset through that method instead of
|      executeForCredentialRotation() is the regression this pins.
|   3. The blast radius is one account. Another user's credentials survive, and
|      so does the GUEST session row — the one the reset request itself is
|      holding, since Fortify resets without logging anyone in. That is what
|      makes purging sessions mid-reset safe for the redirect to login.
|   4. The risk notes hold: a non-`database` session driver silently keeps its
|      sessions (there is no user→session index to delete by) and still revokes
|      the tokens, and an event carrying something that is not Authenticatable
|      never turns a successful reset into a 500.
|
| Wiring is exercised, not mocked: the test fires the framework event through
| the real dispatcher, so removing the Event::listen line in
| StarterKitServiceProvider fails this file.
|
| Helpers carry a `prr` prefix — Pest helpers are global for the whole process.
|
*/

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\User\Actions\RevokeUserAccessAction;
use Lvntr\StarterKit\Domain\User\Listeners\RevokeCredentialsOnPasswordReset;

if (! class_exists(User::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/User.php';
}

/**
 * The shipped consumer User model, pointed at a table this file owns.
 *
 * Same reason as tests/Feature/User/ActiveStatusEnforcementTest.php: the
 * shipped model is UUID-keyed with a `status` column, and the revocation path
 * needs HasApiTokens' provider-scoped `tokens()` relation to resolve against a
 * real table on a real connection.
 */
class PasswordResetUser extends User
{
    protected $table = 'password_reset_users';

    // The passkeys() relation derives its key from the class name.
    public function getForeignKey(): string
    {
        return 'user_id';
    }
}

const PRR_CLIENT_ID = '9d0f7777-8888-4999-8aaa-bbbbccccdddd';

function prrUser(string $email = 'ada-reset@example.test', array $attributes = []): PasswordResetUser
{
    return PasswordResetUser::create(array_merge([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => $email,
        'password' => 'Valid-Password-1!',
        'status' => 'active',
    ], $attributes));
}

/**
 * Seed the full credential surface of one account: an access token, the
 * refresh token bound to it, an unredeemed authorization code, a device code
 * and a database session row.
 *
 * @return string the access token id
 */
function prrCredentials(PasswordResetUser $user): string
{
    $tokenId = Str::random(80);

    DB::table('oauth_access_tokens')->insert([
        'id' => $tokenId,
        'user_id' => $user->getKey(),
        'client_id' => PRR_CLIENT_ID,
        'name' => 'stolen token',
        'scopes' => '[]',
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    DB::table('oauth_refresh_tokens')->insert([
        'id' => Str::random(80),
        'access_token_id' => $tokenId,
        'revoked' => false,
        'expires_at' => now()->addDays(14),
    ]);

    DB::table('oauth_auth_codes')->insert([
        'id' => Str::random(80),
        'user_id' => $user->getKey(),
        'client_id' => PRR_CLIENT_ID,
        'scopes' => '[]',
        'revoked' => false,
        'expires_at' => now()->addMinutes(10),
    ]);

    DB::table('oauth_device_codes')->insert([
        'id' => Str::random(80),
        'user_id' => $user->getKey(),
        'client_id' => PRR_CLIENT_ID,
        'user_code' => Str::upper(Str::random(8)),
        'scopes' => '[]',
        'revoked' => false,
        'user_approved_at' => now(),
        'last_polled_at' => now(),
        'expires_at' => now()->addMinutes(10),
    ]);

    prrSession($user->getKey());

    return $tokenId;
}

/** Write one session row. A null owner is the guest session of a reset request. */
function prrSession(?string $userId): string
{
    $id = Str::random(40);

    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $userId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'pest',
        'payload' => base64_encode(serialize([])),
        'last_activity' => time(),
    ]);

    return $id;
}

function prrPasskey(PasswordResetUser $user): void
{
    $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => Str::random(32),
        'credential' => ['aaguid' => null],
    ]);
}

/** Quiet: the audit event looks the owner up in `users`, which this file does not have. */
function prrSocialAccount(PasswordResetUser $user, string $provider): void
{
    SocialAccount::query()->createQuietly([
        'user_id' => $user->getKey(),
        'provider' => $provider,
        'provider_user_id' => 'synthetic-'.Str::random(16),
        'email' => 'synthetic-link@example.test',
    ]);
}

/** Whether every credential class seeded for this account is still usable. */
function prrCredentialsLive(PasswordResetUser $user, string $tokenId): bool
{
    return DB::table('oauth_access_tokens')->where('id', $tokenId)->where('revoked', false)->exists()
        && DB::table('oauth_refresh_tokens')->where('access_token_id', $tokenId)->where('revoked', false)->exists()
        && DB::table('oauth_auth_codes')->where('user_id', $user->getKey())->where('revoked', false)->exists()
        && DB::table('oauth_device_codes')->where('user_id', $user->getKey())->where('revoked', false)->exists()
        && DB::table('sessions')->where('user_id', $user->getKey())->exists();
}

/** Whether every credential class seeded for this account is gone. */
function prrCredentialsRevoked(PasswordResetUser $user, string $tokenId): bool
{
    return ! DB::table('oauth_access_tokens')->where('id', $tokenId)->where('revoked', false)->exists()
        && ! DB::table('oauth_refresh_tokens')->where('access_token_id', $tokenId)->where('revoked', false)->exists()
        && ! DB::table('oauth_auth_codes')->where('user_id', $user->getKey())->where('revoked', false)->exists()
        && ! DB::table('oauth_device_codes')->where('user_id', $user->getKey())->where('revoked', false)->exists()
        && ! DB::table('sessions')->where('user_id', $user->getKey())->exists();
}

beforeEach(function (): void {
    config(['activitylog.enabled' => false]);
    config(['auth.providers.users.model' => PasswordResetUser::class]);
    config(['session.driver' => 'database']);
    config(['session.connection' => null]);
    config(['session.table' => 'sessions']);

    // Mirrors stubs/database/migrations/0001_01_01_000000_create_users_table.php.
    Schema::create('password_reset_users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('first_name');
        $table->string('last_name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->timestamp('password_changed_at')->nullable();
        $table->text('two_factor_secret')->nullable();
        $table->text('two_factor_recovery_codes')->nullable();
        $table->timestamp('two_factor_confirmed_at')->nullable();
        $table->rememberToken();
        $table->string('status')->nullable()->default('active');
        $table->string('timezone', 64)->nullable();
        $table->softDeletes();
        $table->timestamps();
    });

    // Same shape as the published sessions table: a UUID owner, nullable so a
    // guest session can exist.
    Schema::create('sessions', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->uuid('user_id')->nullable()->index();
        $table->string('ip_address', 45)->nullable();
        $table->text('user_agent')->nullable();
        $table->longText('payload');
        $table->integer('last_activity')->index();
    });

    // Passport tables, copied from the migrations the kit publishes
    // (stubs/database/migrations/2026_03_04_2051*).
    Schema::create('oauth_clients', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->nullableUuidMorphs('owner');
        $table->string('name');
        $table->string('secret')->nullable();
        $table->string('provider')->nullable();
        $table->text('redirect_uris');
        $table->text('grant_types');
        $table->boolean('revoked');
        $table->timestamps();
    });

    Schema::create('oauth_access_tokens', function (Blueprint $table): void {
        $table->char('id', 80)->primary();
        $table->uuid('user_id')->nullable()->index();
        $table->uuid('client_id');
        $table->string('name')->nullable();
        $table->text('scopes')->nullable();
        $table->boolean('revoked');
        $table->timestamps();
        $table->dateTime('expires_at')->nullable();
    });

    Schema::create('oauth_refresh_tokens', function (Blueprint $table): void {
        $table->char('id', 80)->primary();
        $table->char('access_token_id', 80)->index();
        $table->boolean('revoked');
        $table->dateTime('expires_at')->nullable();
    });

    Schema::create('oauth_auth_codes', function (Blueprint $table): void {
        $table->char('id', 80)->primary();
        $table->uuid('user_id')->index();
        $table->uuid('client_id');
        $table->text('scopes')->nullable();
        $table->boolean('revoked');
        $table->dateTime('expires_at')->nullable();
    });

    Schema::create('oauth_device_codes', function (Blueprint $table): void {
        $table->char('id', 80)->primary();
        $table->uuid('user_id')->nullable()->index();
        $table->uuid('client_id')->index();
        $table->char('user_code', 8)->unique();
        $table->text('scopes');
        $table->boolean('revoked');
        $table->dateTime('user_approved_at')->nullable();
        $table->dateTime('last_polled_at')->nullable();
        $table->dateTime('expires_at')->nullable();
    });

    // Same columns as the laravel/passkeys migration, with a UUID owner.
    Schema::create('passkeys', function (Blueprint $table): void {
        $table->id();
        $table->uuid('user_id')->index();
        $table->string('name');
        $table->string('credential_id')->unique();
        $table->json('credential');
        $table->timestamp('last_used_at')->nullable();
        $table->timestamps();
    });

    // Same columns as the kit's migration, without the foreign key.
    Schema::create('sk_social_accounts', function (Blueprint $table): void {
        $table->id();
        $table->uuid('user_id');
        $table->string('provider', 32);
        $table->string('provider_user_id', 191);
        $table->string('email')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamps();
        $table->unique(['user_id', 'provider']);
        $table->unique(['provider', 'provider_user_id']);
    });

    DB::table('oauth_clients')->insert([
        'id' => PRR_CLIENT_ID,
        'owner_type' => null,
        'owner_id' => null,
        'name' => 'Password reset test client',
        'secret' => null,
        // Matches auth.providers.users, so HasApiTokens::tokens() keeps the
        // token inside this account's provider scope.
        'provider' => 'users',
        'redirect_uris' => '[]',
        'grant_types' => '["password"]',
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

// ──────────────────────────────────────────────────────────────────────────────
// 1. The whole credential surface goes
// ──────────────────────────────────────────────────────────────────────────────

it('revokes every credential of the account when the password is reset', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);

    expect(prrCredentialsLive($user, $tokenId))->toBeTrue();

    event(new PasswordReset($user));

    // The finding, reproduced: before the listener, the stolen access token and
    // the refresh token behind it both survived the reset, and so did every
    // open browser session.
    expect(prrCredentialsRevoked($user, $tokenId))->toBeTrue();
});

// ──────────────────────────────────────────────────────────────────────────────
// 2. Status-independent — the regression that a "reuse execute()" fix causes
// ──────────────────────────────────────────────────────────────────────────────

it('revokes on a reset even when the account stays active and status enforcement is off', function (): void {
    // Both gates that make RevokeUserAccessAction::execute() a no-op: the kill
    // switch is off AND the status does not transition into a denied value.
    config(['starter-kit.security.enforce_active_status' => false]);

    $user = prrUser();
    $tokenId = prrCredentials($user);

    event(new PasswordReset($user));

    expect(prrCredentialsRevoked($user, $tokenId))->toBeTrue()
        // The reset changes nothing about the account's standing — it must stay
        // usable the moment the owner logs back in.
        ->and($user->refresh()->status)->toBe('active');
});

// ──────────────────────────────────────────────────────────────────────────────
// 3. Blast radius: one account, and never the reset request's own session
// ──────────────────────────────────────────────────────────────────────────────

it('leaves other accounts and the guest session of the reset request alone', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);

    $bystander = prrUser('grace-reset@example.test');
    $bystanderToken = prrCredentials($bystander);

    // Fortify resets WITHOUT logging anyone in, so the session behind the reset
    // request belongs to a guest. If the purge matched it, the redirect to
    // login would lose its flashed status message.
    $guestSession = prrSession(null);

    event(new PasswordReset($user));

    expect(prrCredentialsRevoked($user, $tokenId))->toBeTrue()
        ->and(prrCredentialsLive($bystander, $bystanderToken))->toBeTrue()
        ->and(DB::table('sessions')->where('id', $guestSession)->exists())->toBeTrue();
});

// ──────────────────────────────────────────────────────────────────────────────
// 4. Risk notes — the two documented silent skips
// ──────────────────────────────────────────────────────────────────────────────

it('still revokes the tokens but touches no session row on a non-database session driver', function (): void {
    // file/redis/cookie stores have no user→session index, so there is nothing
    // to delete without scanning the whole store. The tokens are unaffected by
    // that limitation and must still go.
    config(['session.driver' => 'redis']);

    $user = prrUser();
    $tokenId = prrCredentials($user);

    event(new PasswordReset($user));

    expect(DB::table('oauth_access_tokens')->where('id', $tokenId)->where('revoked', false)->exists())->toBeFalse()
        ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $tokenId)->where('revoked', false)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $user->getKey())->exists())->toBeTrue();
});

it('does not fail a reset whose event carries something that is not an authenticatable', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);

    // A consumer firing the framework event with an id rather than the model.
    // Nothing is revoked — there is no account to resolve — but the reset that
    // already committed must not become a 500 the user retries with a token the
    // broker has consumed.
    (new RevokeCredentialsOnPasswordReset(app(RevokeUserAccessAction::class)))
        ->handle(new PasswordReset($user->getKey()));

    expect(prrCredentialsLive($user, $tokenId))->toBeTrue();
});

// ──────────────────────────────────────────────────────────────────────────────
// 5. The other two doors: a password CHANGE and a deleted account
// ──────────────────────────────────────────────────────────────────────────────

it('revokes everything on a password change except the session it was made from', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);
    $current = prrSession($user->getKey());

    $session = app('session')->driver('array');
    $session->setId($current);
    $request = Request::create('/user/password', 'PUT');
    $request->setLaravelSession($session);
    app()->instance('request', $request);

    event(new PasswordUpdatedViaController($user));

    expect(DB::table('oauth_access_tokens')->where('id', $tokenId)->value('revoked'))->toBeTruthy()
        ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $tokenId)->value('revoked'))->toBeTruthy()
        ->and(DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all())->toBe([$current]);
});

it('revokes everything when the account is deleted', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);

    // The provider listens on the shipped class name; the fixture is a subclass.
    event('eloquent.deleted: '.User::class, $user);

    expect(prrCredentialsRevoked($user, $tokenId))->toBeTrue();
});

it('rotates the remember token on a soft delete, so a restore revives no cookie', function (): void {
    $user = prrUser();
    $user->forceFill(['remember_token' => 'synthetic-remember'])->saveQuietly();
    // A narrowed SELECT leaves the column unloaded, not absent.
    $user = PasswordResetUser::query()->select('id')->findOrFail($user->getKey());
    $user->delete();

    event('eloquent.deleted: '.User::class, $user);

    expect(DB::table('password_reset_users')->where('id', $user->getKey())->value('remember_token'))
        ->toBeString()->not->toBe('synthetic-remember');
});

it('leaves the session of an operator impersonating the account to the middleware', function (array $guards, int $kept): void {
    config(['starter-kit.security.active_status_guards' => $guards]);
    $user = prrUser();
    prrCredentials($user);
    DB::table('sessions')->insert([
        'id' => 'operator-session',
        'user_id' => $user->getKey(),
        'payload' => base64_encode(serialize(['impersonator_id' => 'operator'])),
        'last_activity' => time(),
    ]);

    // The key name in flashed input does not make a session an impersonating one.
    DB::table('sessions')->insert([
        'id' => 'lookalike-session',
        'user_id' => $user->getKey(),
        'payload' => base64_encode(serialize(['_old_input' => ['impersonator_id' => 'x'], 'note' => 'impersonator_id'])),
        'last_activity' => time(),
    ]);

    app(RevokeUserAccessAction::class)->execute($user, 'active', 'inactive');

    expect(DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all())
        ->toBe($kept === 1 ? ['operator-session'] : []);
})->with([
    'web guard enforced' => [['web', 'api'], 1],
    'nothing would cut it later' => [['api'], 0],
]);

// ──────────────────────────────────────────────────────────────────────────────
// 6. Passkeys
// ──────────────────────────────────────────────────────────────────────────────

it('drops the passkeys of the account on a reset and on a delete, and logs how many', function (Closure $trigger, string $message): void {
    $user = prrUser();
    prrPasskey($user);
    prrPasskey($user);

    $bystander = prrUser('grace-reset@example.test');
    prrPasskey($bystander);

    Log::spy();
    $trigger($user);

    expect(DB::table('passkeys')->pluck('user_id')->all())->toBe([$bystander->getKey()]);

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $line, array $context): bool => str_contains($line, $message) && $context['passkeys'] === 2)
        ->once();
})->with([
    'password reset' => [fn (User $user) => event(new PasswordReset($user)), 'password was reset'],
    'soft delete' => [function (User $user): void {
        $user->delete();
        event('eloquent.deleted: '.User::class, $user);
    }, 'user was deleted'],
]);

it('keeps the passkeys when the owner changes the password on the profile screen', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);
    prrPasskey($user);

    event(new PasswordUpdatedViaController($user));

    expect($user->passkeys()->count())->toBe(1)
        // The listener did run.
        ->and(DB::table('oauth_access_tokens')->where('id', $tokenId)->value('revoked'))->toBeTruthy();
});

it('completes a reset whose passkeys cannot be deleted', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);
    Schema::drop('passkeys');

    event(new PasswordReset($user));

    expect(prrCredentialsRevoked($user, $tokenId))->toBeTrue();
});

// ──────────────────────────────────────────────────────────────────────────────
// 7. Linked social accounts
// ──────────────────────────────────────────────────────────────────────────────

it('drops the linked social accounts on a reset and on a delete, and logs how many', function (Closure $trigger, string $message): void {
    $user = prrUser();
    prrSocialAccount($user, 'google');
    prrSocialAccount($user, 'github');

    $bystander = prrUser('grace-reset@example.test');
    prrSocialAccount($bystander, 'google');

    Log::spy();
    $trigger($user);

    expect(DB::table('sk_social_accounts')->pluck('user_id')->all())->toBe([$bystander->getKey()]);

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $line, array $context): bool => str_contains($line, $message) && $context['social_accounts'] === 2)
        ->once();
})->with([
    'password reset' => [fn (User $user) => event(new PasswordReset($user)), 'password was reset'],
    'soft delete' => [function (User $user): void {
        $user->delete();
        event('eloquent.deleted: '.User::class, $user);
    }, 'user was deleted'],
]);

it('keeps the linked social accounts on an own password change and on deactivation', function (Closure $trigger): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);
    prrSocialAccount($user, 'google');

    $trigger($user);

    expect(DB::table('sk_social_accounts')->where('user_id', $user->getKey())->count())->toBe(1)
        // The revocation did run.
        ->and(DB::table('oauth_access_tokens')->where('id', $tokenId)->value('revoked'))->toBeTruthy();
})->with([
    'own password change' => [fn (User $user) => event(new PasswordUpdatedViaController($user))],
    'deactivation' => [fn (User $user) => app(RevokeUserAccessAction::class)->execute($user, 'active', 'inactive')],
]);

it('completes a reset while the social accounts table is not migrated yet', function (): void {
    $user = prrUser();
    $tokenId = prrCredentials($user);
    prrPasskey($user);
    Schema::drop('sk_social_accounts');

    event(new PasswordReset($user));

    expect(prrCredentialsRevoked($user, $tokenId))->toBeTrue()
        ->and($user->passkeys()->count())->toBe(0);
});
