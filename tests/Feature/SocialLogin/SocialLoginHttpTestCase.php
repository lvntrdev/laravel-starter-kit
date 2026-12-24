<?php

/*
|--------------------------------------------------------------------------
| Social login over HTTP — shared case of the security tests
|--------------------------------------------------------------------------
|
| The kit's real routes, Socialite's real drivers (state, PKCE, code exchange),
| the shipped FortifyServiceProvider and CreateNewUser, and the shipped table
| migration, on top of the passkey harness' Fortify boot and inline tables.
| Only the provider's HTTP answers are synthetic. Every value a test must never
| find in a log, an audit row or a page starts with `sentinel-`.
|
*/

namespace Lvntr\StarterKit\Tests\Feature\SocialLogin;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\PasswordValidationRules;
use App\Enums\RoleEnum;
use App\Models\Setting;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use App\Support\PasswordPolicy;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\Response as ProviderResponse;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Laravel\Fortify\Fortify;
use Laravel\Socialite\SocialiteManager;
use Lvntr\StarterKit\Bootstrap;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

$stubs = dirname(__DIR__, 3).'/stubs/app';

foreach ([
    RoleEnum::class => '/Enums/RoleEnum.php',
    Setting::class => '/Models/Setting.php',
    PasswordPolicy::class => '/Support/PasswordPolicy.php',
    PasswordValidationRules::class => '/Actions/Fortify/PasswordValidationRules.php',
    CreateNewUser::class => '/Actions/Fortify/CreateNewUser.php',
    FortifyServiceProvider::class => '/Providers/FortifyServiceProvider.php',
] as $class => $path) {
    if (! class_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
        require_once $stubs.$path;
    }
}

/** Socialite's manager with the provider's HTTP answers queued and its requests recorded. */
class RecordingSocialite extends SocialiteManager
{
    public MockHandler $http;

    /** @var list<array<string, mixed>> */
    public array $history = [];

    public function buildProvider($provider, $config)
    {
        $stack = HandlerStack::create($this->http);
        $stack->push(GuzzleMiddleware::history($this->history));
        $config['guzzle']['handler'] = $stack;

        return parent::buildProvider($provider, $config);
    }
}

abstract class SocialLoginHttpTestCase extends PasskeyHttpTestCase
{
    public const PERSON = [
        'sub' => 'sentinel-provider-id',
        'given_name' => 'Ada',
        'family_name' => 'Lovelace',
        'name' => 'Ada Lovelace',
        'email' => 'ada@google.test',
    ];

    public const PASSWORD = 'Valid-Password-1!';

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootSocialLogin();
    }

    protected function tearDown(): void
    {
        // The shipped FortifyServiceProvider sets these statics; they outlive the app.
        Fortify::$authenticateThroughCallback = null;
        Fortify::$authenticateUsingCallback = null;

        parent::tearDown();
    }

    /** The parent rebuilds the application; everything social goes with it. */
    public function reboot(string $passkeys = '1', bool $loginThrottleOff = false): void
    {
        parent::reboot($passkeys, $loginThrottleOff);

        $this->bootSocialLogin();
    }

    private function bootSocialLogin(): void
    {
        app()->register(InertiaServiceProvider::class);

        (require dirname(__DIR__, 3).'/database/migrations/2026_12_22_130000_create_sk_social_accounts_table.php')->up();
        // A registration raises `user.created`; without the tables that is a logged exception.
        (require dirname(__DIR__, 3).'/database/migrations/2026_12_23_100000_create_sk_webhook_tables.php')->up();
        Schema::table('settings', fn (Blueprint $table) => $table->boolean('encrypted')->default(false));

        foreach (['google', 'github'] as $provider) {
            $this->settings('social_login', [
                "{$provider}_enabled" => '1',
                "{$provider}_client_id" => 'synthetic-client-id',
                "{$provider}_client_secret" => 'sentinel-client-secret',
            ]);
        }

        $socialite = new RecordingSocialite(app());
        $socialite->http = new MockHandler;
        app()->instance(SocialiteManager::class, $socialite);

        // The `turnstile` alias a consumer's bootstrap/app.php registers.
        $middleware = new Middleware;
        Bootstrap::middleware($middleware);
        Route::aliasMiddleware('turnstile', $middleware->getMiddlewareAliases()['turnstile']);

        // Views, user creation, limiters and the register gate, as shipped.
        app()->register(FortifyServiceProvider::class);

        // CreateNewUser gives every new account this role.
        DB::table('roles')->insert(['name' => RoleEnum::User->value, 'guard_name' => 'web']);

        $this->logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            $this->logs[] = ['level' => $log->level, 'message' => $log->message, 'context' => $log->context];
        });
    }

    /** @param  array<string, string>  $values */
    public function settings(string $group, array $values): void
    {
        foreach ($values as $key => $value) {
            DB::table('settings')->updateOrInsert(['group' => $group, 'key' => $key], ['value' => $value, 'encrypted' => false]);
        }

        Cache::forget(SettingService::CACHE_KEY);
    }

    public function socialite(): RecordingSocialite
    {
        return app(SocialiteManager::class);
    }

    /** Queued provider answers nobody asked for yet. */
    public function answersLeft(): int
    {
        return $this->socialite()->http->count();
    }

    /**
     * A token answer and a user answer, both good: a refusal that leaves them
     * queued was made before anything was asked of the provider.
     *
     * @param  array<string, mixed>  $person
     */
    public function queueAnswers(array $person = self::PERSON, string $provider = 'google'): void
    {
        $this->socialite()->http->append(
            new ProviderResponse(200, [], (string) json_encode([
                'access_token' => 'sentinel-access-token',
                'refresh_token' => 'sentinel-refresh-token',
            ])),
            new ProviderResponse(200, [], (string) json_encode($person)),
            ...($provider === 'github' ? [new ProviderResponse(200, [], '[{"email":"ada@github.test","primary":true,"verified":true}]')] : []),
        );
    }

    /** @return array<string, string> The query the consent page was opened with. */
    public function consentQuery(string $consentUrl): array
    {
        parse_str((string) parse_url($consentUrl, PHP_URL_QUERY), $sent);

        expect($sent)->toHaveKeys(['state', 'code_challenge']);

        return $sent;
    }

    /** The address the provider sends the browser back to. */
    public function callbackPath(string $consentUrl, string $provider = 'google', array $query = []): string
    {
        return "/auth/{$provider}/callback?".http_build_query(
            $query + ['code' => 'sentinel-code', 'state' => $this->consentQuery($consentUrl)['state']],
        );
    }

    /** A guest presses the provider's button. */
    public function consent(string $provider = 'google'): string
    {
        return (string) $this->get("/auth/{$provider}/redirect")->assertRedirect()->headers->get('Location');
    }

    /**
     * The whole trip of a guest.
     *
     * @param  array<string, mixed>  $person
     * @param  array<string, string>  $query
     */
    public function trip(array $person = self::PERSON, array $query = []): TestResponse
    {
        $consent = $this->consent();
        $this->queueAnswers($person);

        return $this->get($this->callbackPath($consent, 'google', $query));
    }

    /** Sign in with a fresh password confirmation and ask for the consent address. */
    public function startLink(User $user, string $provider = 'google'): string
    {
        return (string) $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson("/auth/{$provider}/link")
            ->assertOk()
            ->json('data.url');
    }

    public function linkedAccount(User $user, string $id = 'sentinel-provider-id', string $provider = 'google'): SocialAccount
    {
        // Quietly: only links made through the flow leave an audit row here.
        return SocialAccount::query()->createQuietly([
            'user_id' => $user->getKey(),
            'provider' => $provider,
            'provider_user_id' => $id,
        ]);
    }

    public function message(string $key, string $provider = 'Google'): string
    {
        $message = __($key, ['provider' => $provider]);

        expect($message)->not->toBe($key);

        return $message;
    }

    /** @return array<string, mixed> The `socialLogin` prop of a real page. */
    public function socialProp(string $path): array
    {
        return $this->get($path, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()])
            ->assertOk()
            ->json('props.socialLogin');
    }

    /** Post the register form; `$token` null leaves the field out. */
    public function register(?string $token, string $email = 'ada@kit.test', array $extra = []): TestResponse
    {
        return $this->post('/register', [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ] + ($token === null ? [] : [PendingSocialIdentity::TOKEN_FIELD => $token]) + $extra);
    }

    /** @return list<string|null> The exception classes behind "social login failed". */
    public function failureCauses(): array
    {
        return array_values(array_map(
            static fn (array $log): ?string => $log['context']['exception'] ?? null,
            array_filter($this->logs, static fn (array $log): bool => $log['message'] === 'starter-kit: social login failed.'),
        ));
    }

    /** The session id of this browser, sent with the requests that follow. */
    public function keepSessionCookie(): string
    {
        $id = session()->getId();
        $this->withCookie((string) config('session.cookie'), $id);

        return $id;
    }
}
