<?php

/*
|--------------------------------------------------------------------------
| Sign in, register and link with a provider account
|--------------------------------------------------------------------------
|
| The kit's real routes, Fortify's real endpoints and Socialite's real drivers:
| state, PKCE and the code exchange run as shipped. Only the provider's HTTP
| answers are synthetic. The table comes from the shipped migration.
|
| These are the main paths and one refusal each.
|
*/

use App\Models\User;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as ProviderResponse;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Fortify;
use Laravel\Socialite\SocialiteManager;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\LinkSocialAccountAction;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\ReadSocialIdentityAction;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\SocialSignInAction;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Lvntr\StarterKit\Domain\SocialLogin\SocialLinkIntent;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

const SLF_GOOGLE = [
    'sub' => 'google-ada',
    'given_name' => 'Ada',
    'family_name' => 'Lovelace',
    'name' => 'Ada Lovelace',
    'email' => 'ada@google.test',
];

/** Socialite's manager with the provider's HTTP answers queued. */
class SlfSocialite extends SocialiteManager
{
    public MockHandler $http;

    public function buildProvider($provider, $config)
    {
        $config['guzzle']['handler'] = HandlerStack::create($this->http);

        return parent::buildProvider($provider, $config);
    }
}

class SlfCreateNewUser implements CreatesNewUsers
{
    public function create(array $input): User
    {
        return User::query()->create([
            'first_name' => $input['first_name'],
            'last_name' => $input['last_name'],
            'email' => $input['email'],
            'password' => $input['password'],
            'status' => 'active',
        ])->refresh();
    }
}

/** @param  array<string, string>  $values */
function slfSettings(string $group, array $values): void
{
    foreach ($values as $key => $value) {
        DB::table('settings')->updateOrInsert(['group' => $group, 'key' => $key], ['value' => $value, 'encrypted' => false]);
    }

    Cache::forget(SettingService::CACHE_KEY);
}

/**
 * Come back from the provider's consent page, as the browser does.
 *
 * @param  array<string, mixed>  $person  the provider's user answer
 * @param  array<string, string>  $query  extra callback parameters
 */
function slfReturn(string $consentUrl, string $provider, array $person, array $query = []): TestResponse
{
    parse_str((string) parse_url($consentUrl, PHP_URL_QUERY), $sent);

    expect($sent)->toHaveKeys(['state', 'code_challenge']);

    app(SocialiteManager::class)->http->append(
        new ProviderResponse(200, [], (string) json_encode(['access_token' => 'synthetic-token'])),
        new ProviderResponse(200, [], (string) json_encode($person)),
        ...($provider === 'github' ? [new ProviderResponse(200, [], '[{"email":"ada@github.test","primary":true,"verified":true}]')] : []),
    );

    return test()->get("/auth/{$provider}/callback?".http_build_query(
        ['code' => 'synthetic-code', 'state' => $sent['state']] + $query,
    ));
}

/**
 * The whole trip of a guest who pressed the provider's button.
 *
 * @param  array<string, mixed>  $person
 * @param  array<string, string>  $query
 */
function slfSignIn(array $person = SLF_GOOGLE, array $query = []): TestResponse
{
    $consent = test()->get('/auth/google/redirect')->assertRedirectContains('https://accounts.google.com/');

    return slfReturn($consent->headers->get('Location'), 'google', $person, $query);
}

/** Sign in with a fresh password confirmation and ask for the consent address. */
function slfStartLink(User $user, string $provider = 'google'): string
{
    return test()->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson("/auth/{$provider}/link")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->json('data.url');
}

function slfAccount(User $user, string $id = 'google-ada'): SocialAccount
{
    // Quietly: only links made through the flow leave an audit row here.
    return SocialAccount::query()->createQuietly([
        'user_id' => $user->getKey(),
        'provider' => 'google',
        'provider_user_id' => $id,
    ]);
}

function slfMessage(string $key, string $provider = 'Google'): string
{
    $message = __($key, ['provider' => $provider]);

    expect($message)->not->toBe($key);

    return $message;
}

/** @return array<string, mixed> The `socialLogin` prop of a real page. */
function slfProp(string $path): array
{
    return test()->get($path, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()])
        ->assertOk()
        ->json('props.socialLogin');
}

beforeEach(function (): void {
    app()->register(InertiaServiceProvider::class);

    (require dirname(__DIR__, 3).'/database/migrations/2026_12_22_130000_create_sk_social_accounts_table.php')->up();
    Schema::table('settings', fn (Blueprint $table) => $table->boolean('encrypted')->default(false));

    foreach (['google', 'github'] as $provider) {
        slfSettings('social_login', [
            "{$provider}_enabled" => '1',
            "{$provider}_client_id" => 'synthetic-client-id',
            "{$provider}_client_secret" => 'synthetic-client-secret',
        ]);
    }

    $socialite = new SlfSocialite(app());
    $socialite->http = new MockHandler;
    app()->instance(SocialiteManager::class, $socialite);

    Fortify::createUsersUsing(SlfCreateNewUser::class);
    Fortify::loginView(fn () => Inertia::render('Auth/Login'));
    Fortify::registerView(fn () => Inertia::render('Auth/Register'));
});

// ── Sign in ─────────────────────────────────────────────────────────────────

it('signs a linked user in, without remember', function (): void {
    $user = $this->passkeyUser();
    $account = slfAccount($user);

    slfSignIn()
        ->assertRedirect('/dashboard')
        ->assertCookieMissing(auth()->guard()->getRecallerName());

    $this->assertAuthenticatedAs($user);
    expect($account->refresh()->last_used_at)->not->toBeNull();
});

it('asks a linked user for the second factor, and still does not remember', function (): void {
    $user = $this->passkeyUser();
    $user->forceFill(['two_factor_secret' => encrypt('synthetic'), 'two_factor_confirmed_at' => now()])->save();
    slfAccount($user);

    slfSignIn(query: ['remember' => '1'])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', $user->getKey())
        ->assertSessionHas('login.remember', false);

    $this->assertGuest();
});

it('refuses a linked user who is not active', function (): void {
    $account = slfAccount($this->passkeyUser(status: 'inactive'));

    slfSignIn()
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', slfMessage(SocialSignInAction::MESSAGE_INACTIVE))
        ->assertSessionMissing('login.id');

    $this->assertGuest();
    expect($account->refresh()->last_used_at)->toBeNull();
});

it('goes back to the login page when the consent is cancelled', function (): void {
    Log::spy();
    $this->get('/auth/google/redirect');

    $this->get('/auth/google/callback?error=access_denied&state=synthetic-state')
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', slfMessage(ReadSocialIdentityAction::MESSAGE_CANCELLED));

    $this->assertGuest();
    Log::shouldHaveReceived('log')
        ->once()
        ->withArgs(fn (string $level, string $message, array $context): bool => $context === ['provider' => 'google', 'error' => 'access_denied']);
});

it('is not there for a provider that is switched off or unknown', function (): void {
    foreach (['microsoft', 'unknown'] as $provider) {
        $this->get("/auth/{$provider}/redirect")->assertNotFound();
        $this->get("/auth/{$provider}/callback")->assertNotFound();
    }
});

// ── Register ────────────────────────────────────────────────────────────────

it('registers an unknown person through the form and links the account', function (): void {
    slfSignIn()->assertRedirect(route('register'));
    $this->assertGuest();

    $prop = slfProp('/register');

    expect($prop['pending'])->toMatchArray([
        'label' => 'Google',
        'email' => 'ada@google.test',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
    ])->and($prop['providers'][0])->toBe([
        'key' => 'google',
        'label' => 'Google',
        'icon' => 'pi pi-google',
        'url' => '/auth/google/redirect',
    ])->and(json_encode($prop))->not->toContain('google-ada');

    $this->post('/register', [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@kit.test',
        'password' => 'Valid-Password-1!',
        PendingSocialIdentity::TOKEN_FIELD => $prop['pending']['token'],
    ])->assertRedirect()->assertSessionMissing(PendingSocialIdentity::SESSION_KEY);

    $user = User::query()->where('email', 'ada@kit.test')->sole();
    $this->assertAuthenticatedAs($user);

    $account = SocialAccount::query()->sole();
    expect($account->user_id)->toBe($user->getKey())
        ->and($account->provider_user_id)->toBe('google-ada')
        ->and($account->email)->toBe('ada@google.test');
});

it('leaves the new account unlinked without the token of the form', function (): void {
    slfSignIn()->assertRedirect(route('register'));

    $this->post('/register', [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@kit.test',
        'password' => 'Valid-Password-1!',
    ])->assertRedirect()->assertSessionMissing(PendingSocialIdentity::SESSION_KEY);

    $this->assertAuthenticated();
    expect(SocialAccount::query()->count())->toBe(0);
});

it('drops the pending identity when the login page opens', function (): void {
    slfSignIn()->assertRedirect(route('register'));

    expect(slfProp('/login')['pending'])->toBeNull()
        ->and(slfProp('/register')['pending'])->toBeNull();
});

it('refuses an unknown person while registration is closed, whether the email exists or not', function (string $email): void {
    slfSettings('auth', ['registration' => '0']);
    $this->passkeyUser('known@kit.test');

    slfSignIn(['email' => $email] + SLF_GOOGLE)
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', slfMessage(SocialSignInAction::MESSAGE_UNKNOWN))
        ->assertSessionMissing(PendingSocialIdentity::SESSION_KEY);

    $this->assertGuest();
})->with(['known@kit.test', 'new@kit.test']);

// ── Link ────────────────────────────────────────────────────────────────────

it('links, lists and unlinks an account of the signed-in user', function (): void {
    $user = $this->passkeyUser();
    DB::table('activity_log')->delete();

    $consent = slfStartLink($user, 'github');
    expect($consent)->toStartWith('https://github.com/login/oauth/authorize');

    // GitHub sends a numeric id, and the email in an answer of its own.
    slfReturn($consent, 'github', ['id' => 12345, 'node_id' => 'synthetic-node', 'login' => 'ada', 'name' => 'Ada Lovelace', 'avatar_url' => null])
        ->assertRedirect('/profile')
        ->assertSessionHas('success', slfMessage(LinkSocialAccountAction::MESSAGE_LINKED, 'GitHub'))
        ->assertSessionMissing(SocialLinkIntent::SESSION_KEY);

    expect(DB::table('sk_social_accounts')->sole())
        ->user_id->toBe($user->getKey())
        ->provider_user_id->toBe('12345')
        ->email->toBe('ada@github.test');

    $accounts = $this->getJson('/social-accounts')->assertOk()->json('data');
    expect(array_column($accounts, 'linked', 'provider'))->toBe(['google' => false, 'github' => true])
        ->and(array_keys($accounts[1]))->toBe(['provider', 'label', 'icon', 'linked', 'email', 'linked_at', 'last_used_at']);

    // A provider that was switched off must not keep its link alive.
    slfSettings('social_login', ['github_enabled' => '0']);
    $this->deleteJson('/auth/github/link')->assertNoContent();

    expect(SocialAccount::query()->count())->toBe(0)
        ->and(DB::table('activity_log')->where('log_name', 'audit')->orderBy('id')->pluck('event')->all())
        ->toBe(['created', 'deleted']);
});

it('refuses to link an account that belongs to someone else', function (): void {
    slfAccount($this->passkeyUser('owner@kit.test'));
    $user = $this->passkeyUser();

    slfReturn(slfStartLink($user), 'google', SLF_GOOGLE)
        ->assertRedirect('/profile')
        ->assertSessionHas('error', slfMessage(LinkSocialAccountAction::MESSAGE_TAKEN));

    expect(SocialAccount::query()->where('user_id', $user->getKey())->exists())->toBeFalse();
});

it('neither links nor signs in when the session and the intent disagree', function (): void {
    $user = $this->passkeyUser();
    $consent = slfStartLink($user);

    // Signed in, but nobody asked for a link.
    session()->forget(SocialLinkIntent::SESSION_KEY);
    slfReturn($consent, 'google', SLF_GOOGLE)
        ->assertRedirect('/profile')
        ->assertSessionHas('error', slfMessage(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED));
    expect(SocialAccount::query()->count())->toBe(0);

    // The link was asked for, but the user is signed out now.
    slfAccount($user);
    $consent = slfStartLink($user);
    auth()->guard()->logout();
    slfReturn($consent, 'google', SLF_GOOGLE)
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', slfMessage(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED));
    $this->assertGuest();
});
