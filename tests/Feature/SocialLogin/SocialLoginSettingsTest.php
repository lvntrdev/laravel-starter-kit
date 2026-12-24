<?php

/*
|--------------------------------------------------------------------------
| Settings > Security > Social login — providers, keys and the table
|--------------------------------------------------------------------------
|
| The settings write is driven over the shipped vendor route. The provider
| tests build the real Socialite drivers from the stored settings; nothing here
| talks to a provider.
|
*/

use App\Models\Setting;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Two\AbstractProvider;
use Lvntr\StarterKit\Domain\Setting\Actions\UpdateSettingsAction;
use Lvntr\StarterKit\Domain\Setting\Queries\SettingsDefaultsQuery;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Tests\DatabaseTestCase;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;
use Symfony\Component\Process\Process;

// Bound here, not in Pest.php: other files in this directory use another base class.
uses(DatabaseTestCase::class);

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

class SocialSettingsTestUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}

function socialAccountsMigration(): Migration
{
    return require __DIR__.'/../../../database/migrations/2026_12_22_130000_create_sk_social_accounts_table.php';
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function socialSettingsPayload(array $overrides = []): array
{
    $payload = ['microsoft_tenant' => null];

    foreach (SocialProviders::keys() as $key) {
        $payload += ["{$key}_enabled" => false, "{$key}_client_id" => null, "{$key}_client_secret" => null];
    }

    return $overrides + $payload;
}

function socialSettingRow(string $key): ?TestSetting
{
    return TestSetting::query()->where('group', 'social_login')->where('key', $key)->first();
}

/**
 * The provider with a session on its request, as the web group gives it.
 */
function socialDriver(string $key): AbstractProvider
{
    $request = Request::create('/');
    $request->setLaravelSession(app('session.store'));

    return SocialProviders::driver($key)->setRequest($request);
}

/** @return array<string, string> */
function socialAuthorizeQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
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

    $this->actingAs(SocialSettingsTestUser::query()->create([
        'name' => 'Ayse', 'email' => 'ayse@example.test', 'password' => 'x',
    ])->refresh());
});

afterEach(function (): void {
    CheckResourcePermission::flushCache();
    Schema::dropIfExists('permissions');
    Schema::dropIfExists('activity_log');
    Schema::dropIfExists('sk_social_accounts');
});

// ── Settings write ───────────────────────────────────────────────────────────

it('refuses the settings write without settings.update', function (): void {
    $this->abilities = ['settings.read'];

    $this->putJson('/settings/social-login', socialSettingsPayload())->assertForbidden();

    expect(TestSetting::query()->where('group', 'social_login')->count())->toBe(0);
});

it('encrypts the secret although the app\'s own settings service does not know it', function (): void {
    // What an app that ejected Setting before social login existed ends up in:
    // its model hands the group to its own SettingService.
    app()->bind(UpdateSettingsAction::class, fn () => new class extends UpdateSettingsAction
    {
        public function execute(string $group, BaseDTO $dto): void
        {
            foreach ($dto->toArray() as $key => $value) {
                TestSetting::query()->create(['group' => $group, 'key' => $key, 'value' => $value, 'encrypted' => false]);
            }
        }
    });

    $this->put('/settings/social-login', socialSettingsPayload([
        'google_enabled' => true, 'google_client_id' => 'id', 'google_client_secret' => 'google-secret-plaintext',
    ]))->assertSessionHasNoErrors();

    expect(socialSettingRow('google_client_secret'))
        ->encrypted->toBeTruthy()
        ->value->not->toContain('google-secret-plaintext');
});

it('keeps a typed secret out of the session when the form is refused', function (): void {
    $this->put('/settings/social-login', socialSettingsPayload([
        'microsoft_tenant' => 'not a tenant', 'google_client_id' => 'id', 'google_client_secret' => 'google-secret-plaintext',
    ]))->assertSessionHasErrors('microsoft_tenant');

    expect(session()->getOldInput('google_client_id'))->toBe('id')
        ->and(print_r(session()->all(), true))->not->toContain('google-secret-plaintext');
});

it('stores every provider and never lets a secret out', function (): void {
    $payload = ['microsoft_tenant' => 'organizations'];
    $secrets = [];

    foreach (SocialProviders::keys() as $key) {
        $secrets[$key] = "{$key}-secret-plaintext";
        $payload["{$key}_enabled"] = true;
        $payload["{$key}_client_id"] = "{$key}-id";
        $payload["{$key}_client_secret"] = $secrets[$key];
    }

    $this->put('/settings/social-login', $payload)
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Social login settings updated.');

    // The whole settings page payload, as the panel receives it.
    $page = app(SettingsDefaultsQuery::class)->all();
    $defaults = $page['social_login'];
    $audit = DB::table('activity_log')->get()->toJson();

    foreach ($secrets as $key => $secret) {
        $row = socialSettingRow("{$key}_client_secret");

        expect($row->encrypted)->toBeTrue()
            ->and($row->value)->not->toContain($secret)
            ->and(app(SettingService::class)->getValue("social_login.{$key}_client_secret"))->toBe($secret)
            ->and(json_encode($page))->not->toContain($secret)
            ->and($audit)->not->toContain($secret)
            ->and(json_encode(config()->all()))->not->toContain($secret);
    }

    expect($defaults['supported'])->toBeTrue()
        ->and($defaults['microsoft_tenant'])->toBe('organizations')
        ->and($defaults['providers'][1])->toBe([
            'key' => 'github',
            'label' => 'GitHub',
            'enabled' => true,
            'client_id' => 'github-id',
            'client_secret_is_set' => true,
            'callback_url' => 'http://localhost/auth/github/callback',
        ])
        ->and(SocialProviders::enabled())->toBe(['google', 'github', 'microsoft']);
});

it('reports every provider as off before anything is stored', function (): void {
    $defaults = app(SettingsDefaultsQuery::class)->socialLogin();

    expect(array_column($defaults['providers'], 'key'))->toBe(['google', 'github', 'microsoft'])
        ->and(array_unique(array_column($defaults['providers'], 'enabled')))->toBe([false])
        ->and(array_unique(array_column($defaults['providers'], 'client_secret_is_set')))->toBe([false])
        ->and($defaults['microsoft_tenant'])->toBeNull()
        ->and(SocialProviders::enabled())->toBe([]);
});

it('needs an id and a secret to switch a provider on', function (string $key): void {
    $this->putJson('/settings/social-login', socialSettingsPayload(["{$key}_enabled" => true]))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(["{$key}_client_id", "{$key}_client_secret"]);

    expect(socialSettingRow("{$key}_enabled"))->toBeNull();
})->with(['google', 'github', 'microsoft']);

it('keeps the stored secret when the field is left blank', function (?string $blank): void {
    Setting::setGroup('social_login', ['google_client_secret' => 'stored-secret']);

    $this->put('/settings/social-login', socialSettingsPayload([
        'google_enabled' => true, 'google_client_id' => 'google-id', 'google_client_secret' => $blank,
    ]))->assertSessionHasNoErrors();

    expect(app(SettingService::class)->getValue('social_login.google_client_secret'))->toBe('stored-secret')
        ->and(SocialProviders::enabled())->toBe(['google']);

    // Switching off keeps it too.
    $this->put('/settings/social-login', socialSettingsPayload(['google_client_id' => 'google-id']))
        ->assertSessionHasNoErrors();

    expect(app(SettingService::class)->getValue('social_login.google_client_secret'))->toBe('stored-secret')
        ->and(SocialProviders::enabled())->toBe([]);
})->with(['null' => [null], 'empty' => ['']]);

it('accepts a known audience, a directory id or a domain as the Microsoft tenant', function (string $tenant): void {
    $this->put('/settings/social-login', socialSettingsPayload(['microsoft_tenant' => $tenant]))
        ->assertSessionHasNoErrors();

    expect(socialSettingRow('microsoft_tenant')->value)->toBe($tenant);
})->with([
    'common', 'organizations', 'consumers',
    '72f988bf-86f1-41af-91ab-2d7cd011db47',
    'contoso.onmicrosoft.com', 'my-company.com.tr',
]);

it('refuses a tenant that could change the URL', function (string $tenant): void {
    $this->putJson('/settings/social-login', socialSettingsPayload(['microsoft_tenant' => $tenant]))
        ->assertOnlyJsonValidationErrors(['microsoft_tenant']);

    // The provider checks again: a value can reach the store another way.
    Setting::setGroup('social_login', [
        'microsoft_enabled' => '1', 'microsoft_client_id' => 'id', 'microsoft_client_secret' => 'secret',
        'microsoft_tenant' => $tenant,
    ]);

    expect(fn () => SocialProviders::driver('microsoft'))->toThrow(InvalidArgumentException::class);
})->with([
    'everyone', '../common', 'common/evil', 'evil.com/x', 'evil.com?x=1', 'evil.com#', 'user@evil.com',
    '10.0.0.1', '-bad.com', 'contoso..com', '72f988bf-86f1-41af-91ab-2d7cd011db4', "common\nx",
]);

it('does not accept a tenant with a trailing newline', function (): void {
    expect(preg_match(SocialProviders::MICROSOFT_TENANT_PATTERN, "common\n"))->toBe(0)
        ->and(preg_match(SocialProviders::MICROSOFT_TENANT_PATTERN, "contoso.com\n"))->toBe(0);
});

// ── Providers ────────────────────────────────────────────────────────────────

it('offers a provider only when it is switched on and complete', function (array $stored): void {
    Setting::setGroup('social_login', $stored);

    expect(SocialProviders::enabled())->toBe([])
        ->and(fn () => SocialProviders::driver('google'))->toThrow(InvalidArgumentException::class);
})->with([
    'off' => [['google_enabled' => '0', 'google_client_id' => 'id', 'google_client_secret' => 'secret']],
    'no id' => [['google_enabled' => '1', 'google_client_id' => null, 'google_client_secret' => 'secret']],
    'no secret' => [['google_enabled' => '1', 'google_client_id' => 'id']],
]);

it('offers nothing while the settings store is unreadable', function (): void {
    app(SettingService::class)->getGroup('social_login');
    cache()->flush();
    Schema::drop('settings');

    expect(SocialProviders::enabled())->toBe([]);
});

it('refuses a provider outside the catalogue', function (): void {
    expect(fn () => SocialProviders::driver('facebook'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SocialProviders::label('facebook'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SocialProviders::callbackUrl('../x'))->toThrow(InvalidArgumentException::class);
});

it('starts every provider with state, PKCE and the fixed callback', function (string $key, string $address): void {
    Setting::setGroup('social_login', [
        "{$key}_enabled" => '1', "{$key}_client_id" => 'the-id', "{$key}_client_secret" => 'the-secret',
    ]);

    $driver = socialDriver($key);
    $url = $driver->redirect()->getTargetUrl();
    $query = socialAuthorizeQuery($url);

    expect($url)->toStartWith($address.'?')
        ->not->toContain('the-secret')
        ->and($query['client_id'])->toBe('the-id')
        ->and($query['redirect_uri'])->toBe("http://localhost/auth/{$key}/callback")
        ->and($query['state'])->toBe(session('state'))->not->toBeEmpty()
        ->and($query['code_challenge'])->not->toBeEmpty()
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and((new ReflectionProperty(AbstractProvider::class, 'guzzle'))->getValue($driver))->toBe(['timeout' => 10]);
})->with([
    ['google', 'https://accounts.google.com/o/oauth2/auth'],
    ['github', 'https://github.com/login/oauth/authorize'],
    ['microsoft', 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize'],
]);

it('reads a Microsoft account through its own tenant', function (array $profile, ?string $email): void {
    Setting::setGroup('social_login', [
        'microsoft_enabled' => '1', 'microsoft_client_id' => 'the-id', 'microsoft_client_secret' => 'the-secret',
        'microsoft_tenant' => 'contoso.com',
    ]);

    $driver = socialDriver('microsoft');
    $query = socialAuthorizeQuery($driver->redirect()->getTargetUrl());

    expect($query['scope'])->toBe('openid profile User.Read');

    $sent = [];
    $responses = new MockHandler([
        new Response(200, [], json_encode(['access_token' => 'the-token'])),
        new Response(200, [], json_encode($profile)),
    ]);
    $driver->setHttpClient(new Client(['handler' => function ($request, array $options) use (&$sent, $responses) {
        $sent[] = $request;

        return $responses($request, $options);
    }]));

    $request = Request::create('/', 'GET', ['code' => 'the-code', 'state' => $query['state']]);
    $request->setLaravelSession(app('session.store'));
    $user = $driver->setRequest($request)->user();

    parse_str((string) $sent[0]->getBody(), $tokenRequest);

    expect((string) $sent[0]->getUri())->toBe('https://login.microsoftonline.com/contoso.com/oauth2/v2.0/token')
        ->and($tokenRequest['code_verifier'])->not->toBeEmpty()
        ->and((string) $sent[1]->getUri())->toBe('https://graph.microsoft.com/v1.0/me')
        ->and($sent[1]->getHeaderLine('Authorization'))->toBe('Bearer the-token')
        ->and($user->getId())->toBe($profile['id'] ?? null)
        ->and($user->getEmail())->toBe($email)
        ->and($user->givenName)->toBe($profile['givenName'] ?? null)
        ->and($user->surname)->toBe($profile['surname'] ?? null);
})->with([
    'mail' => [
        ['id' => 'Ab1', 'givenName' => 'Ada', 'surname' => 'Lovelace', 'mail' => 'ada@contoso.com', 'userPrincipalName' => 'upn@contoso.com'],
        'ada@contoso.com',
    ],
    'no mail' => [['id' => 'Ab1', 'mail' => null, 'userPrincipalName' => 'upn@contoso.com'], 'upn@contoso.com'],
    'empty answer' => [[], null],
]);

it('loads without laravel/socialite and offers nothing', function (): void {
    $script = <<<'PHP'
        $loader = require 'vendor/autoload.php';
        $loader->setPsr4('Laravel\\Socialite\\', []);
        echo json_encode([
            class_exists(Laravel\Socialite\SocialiteManager::class),
            Lvntr\StarterKit\Domain\SocialLogin\SocialProviders::supported(),
            Lvntr\StarterKit\Domain\SocialLogin\SocialProviders::enabled(),
            Lvntr\StarterKit\Domain\SocialLogin\SocialProviders::label('microsoft'),
            class_exists(Lvntr\StarterKit\Domain\Setting\Queries\SettingsDefaultsQuery::class),
            class_exists(Lvntr\StarterKit\Http\Controllers\Admin\SettingsController::class),
            (new Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateSocialLoginSettingsRequest)->rules() !== [],
        ]);
        PHP;

    $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 3));
    $process->mustRun();

    expect($process->getOutput())->toBe('[false,false,[],"Microsoft",true,true,true]');
});

// ── Table ────────────────────────────────────────────────────────────────────

it('links one account per provider to a user and one user to an account', function (): void {
    socialAccountsMigration()->up();

    $other = SocialSettingsTestUser::query()->create(['name' => 'B', 'email' => 'b@example.test', 'password' => 'x']);
    $link = fn (mixed $user, string $provider, string $id) => SocialAccount::query()->createQuietly([
        'user_id' => $user->getKey(), 'provider' => $provider, 'provider_user_id' => $id, 'last_used_at' => now(),
    ]);

    $account = $link(auth()->user(), 'google', '1');
    $link(auth()->user(), 'github', '1');

    expect($account->refresh()->last_used_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and(fn () => $link(auth()->user(), 'google', '2'))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => $link($other, 'google', '1'))->toThrow(UniqueConstraintViolationException::class)
        ->and(SocialAccount::query()->count())->toBe(2);

    socialAccountsMigration()->down();

    expect(Schema::hasTable('sk_social_accounts'))->toBeFalse();
});
