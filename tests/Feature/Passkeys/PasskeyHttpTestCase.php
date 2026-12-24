<?php

/*
|--------------------------------------------------------------------------
| Passkeys over HTTP — shared harness
|--------------------------------------------------------------------------
|
| Fortify's real passkey routes, the kit's real gates and the shipped
| App\Models\User on a literal `users` table (the soft-delete revocation is
| registered on that class name). The only thing replaced is the WebAuthn
| cryptography: Pest cannot produce a signature, so the verifier returns the
| stored passkey named by the request's rawId and the registrar writes a row.
| Real signatures are covered by the browser test.
|
*/

namespace Lvntr\StarterKit\Tests\Feature\Passkeys;

use App\Models\User;
use App\Providers\SettingsServiceProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Spatie\Permission\PermissionRegistrar;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

require_once __DIR__.'/PasskeyRoutesTestCase.php';

if (! class_exists(User::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/User.php';
}

if (! class_exists(SettingsServiceProvider::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Providers/SettingsServiceProvider.php';
}

/** Skips the signature check only; the lookup by credential id stays real. */
class PasskeyHttpVerifyDouble extends VerifyPasskey
{
    public function __invoke(
        PublicKeyCredential $credential,
        PublicKeyCredentialRequestOptions $options,
        ?PasskeyUser $user = null
    ): Passkey {
        return $this->getPasskey($credential);
    }
}

/** Skips the attestation check only; writes a row and fires the real event. */
class PasskeyHttpStoreDouble extends StorePasskey
{
    public function __invoke(
        Authenticatable $user,
        string $name,
        PublicKeyCredential $credential,
        PublicKeyCredentialCreationOptions $options
    ): Passkey {
        $passkey = $user->passkeys()->create([
            'name' => $name,
            'credential_id' => 'synthetic-added-credential-id',
            'credential' => ['publicKey' => 'synthetic-public-key'],
        ]);

        PasskeyRegistered::dispatch($user, $passkey);

        return $passkey;
    }
}

abstract class PasskeyHttpTestCase extends PasskeyRoutesTestCase
{
    /** Stored `auth.passkeys` for the next boot. */
    public static string $passkeys = '1';

    /** Boot with `auth.login_throttle` stored as off and the app's settings bridge on. */
    public static bool $loginThrottleOff = false;

    protected function setUp(): void
    {
        PasskeyRoutesTestCase::$userModel = User::class;
        PasskeyRoutesTestCase::$setting = self::$passkeys;

        parent::setUp();

        $this->createPasskeyTables();
    }

    protected function tearDown(): void
    {
        self::$passkeys = '1';
        self::$loginThrottleOff = false;

        parent::tearDown();
    }

    /** Boot again with another stored state; the in-memory database starts empty. */
    public function reboot(string $passkeys = '1', bool $loginThrottleOff = false): void
    {
        self::$loginThrottleOff = $loginThrottleOff;
        PasskeyRoutesTestCase::$setting = $passkeys;

        $this->refreshApplication();
        $this->createPasskeyTables();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        // Fortify copies the model in register(), before this method runs; a real
        // app has its config loaded by then.
        Passkeys::useUserModel(User::class);

        $app['config']->set('passkeys.user_handle_secret', str_repeat('s', 32));
        $app['config']->set('session.driver', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('permission', require dirname(__DIR__, 3).'/vendor/spatie/laravel-permission/config/permission.php');
        $app['config']->set('permission.teams', false);

        if (! self::$loginThrottleOff) {
            return;
        }

        $app['db']->table('settings')->insert(['group' => 'auth', 'key' => 'login_throttle', 'value' => '0']);

        // register() is the shipped one, so the booting() bridge is real.
        $app->register(new class($app) extends SettingsServiceProvider
        {
            public function boot(): void {}
        });
    }

    private function createPasskeyTables(): void
    {
        app()->forgetInstance(PermissionRegistrar::class);

        // Mirrors stubs/database/migrations/0001_01_01_000000_create_users_table.php.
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

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('activity_log', function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableUuidMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->nullableUuidMorphs('causer', 'causer');
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });

        foreach (['permissions', 'roles'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name): void {
                $table->id();
                $table->string('name');
                $table->string('guard_name');

                if ($name === 'roles') {
                    $table->unsignedInteger('sort_order')->default(999);
                }

                $table->timestamps();
            });
        }

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->uuid('model_id');
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->uuid('model_id');
        });
    }

    public function passkeyUser(string $email = 'ada@passkey.test', string $status = 'active'): User
    {
        $user = User::query()->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => $email,
            'password' => 'Valid-Password-1!',
            'status' => $status,
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        return $user->refresh();
    }

    public function passkeyFor(User $user, ?string $credentialId = null): Passkey
    {
        return $user->passkeys()->create([
            'name' => 'Laptop',
            'credential_id' => $credentialId ?? Str::random(32),
            'credential' => ['publicKey' => 'synthetic-public-key'],
        ]);
    }

    public function passkeyCount(User $user): int
    {
        return DB::table('passkeys')->where('user_id', $user->getKey())->count();
    }

    /** Ask for options, then post an assertion for this passkey, as the browser does. */
    public function passkeySignIn(Passkey $passkey, bool $json = true): TestResponse
    {
        app()->instance(VerifyPasskey::class, new PasskeyHttpVerifyDouble);

        $this->getJson('/passkeys/login/options')->assertOk();

        $payload = ['credential' => $this->credentialPayload($passkey->credential_id, [
            'clientDataJSON' => $this->clientData('webauthn.get'),
            'authenticatorData' => self::b64($this->authenticatorData()),
            'signature' => self::b64('not-a-signature'),
        ])];

        return $json ? $this->postJson('/passkeys/login', $payload) : $this->post('/passkeys/login', $payload);
    }

    /** @return array<string, mixed> A body the registration request accepts. */
    public function registrationPayload(string $name = 'New key'): array
    {
        app()->instance(StorePasskey::class, new PasskeyHttpStoreDouble);

        // CBOR map {fmt: "none", attStmt: {}, authData: <bytes>}.
        $data = $this->authenticatorData();
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58".chr(strlen($data)).$data;

        return ['name' => $name, 'credential' => $this->credentialPayload('synthetic-new-id', [
            'clientDataJSON' => $this->clientData('webauthn.create'),
            'attestationObject' => self::b64($attestation),
        ])];
    }

    /**
     * @param  array<string, string>  $response
     * @return array<string, mixed>
     */
    private function credentialPayload(string $credentialId, array $response): array
    {
        // The stored credential_id is the unpadded base64url of rawId.
        $id = rtrim($credentialId, '=');

        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response];
    }

    private function clientData(string $type): string
    {
        return self::b64((string) json_encode([
            'type' => $type,
            'challenge' => self::b64('challenge'),
            'origin' => 'http://localhost',
        ]));
    }

    private function authenticatorData(): string
    {
        return hash('sha256', 'localhost', true)."\x01\x00\x00\x00\x00";
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
