<?php

/*
|--------------------------------------------------------------------------
| Registering with a provider account: one linked account, or an unlinked one
|--------------------------------------------------------------------------
|
| The form is posted to Fortify's endpoint and the shipped CreateNewUser.
|
*/

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\SocialSignInAction;
use Lvntr\StarterKit\Domain\SocialLogin\DTOs\SocialIdentityDTO;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Lvntr\StarterKit\Tests\Feature\SocialLogin\SocialLoginHttpTestCase;

require_once __DIR__.'/SocialLoginHttpTestCase.php';

uses(SocialLoginHttpTestCase::class);

/** Reach the register form from the provider and read its token. */
function ssuToken(): string
{
    test()->trip()->assertRedirect(route('register'));

    return test()->socialProp('/register')['pending']['token'];
}

it('creates one linked account from the form, on a new session id', function (): void {
    $consent = $this->consent();
    $sessionId = $this->keepSessionCookie();
    $this->queueAnswers();

    $this->get($this->callbackPath($consent))->assertRedirect(route('register'));

    $this->assertGuest();
    expect(session()->getId())->not->toBe($sessionId)
        ->and(User::query()->count())->toBe(0);
    $this->defaultCookies = [];

    $pending = $this->socialProp('/register')['pending'];
    expect($pending)->toHaveKeys(['label', 'email', 'first_name', 'last_name', 'token'])
        ->and(json_encode($pending))->not->toContain('sentinel-');

    $this->register($pending['token'])->assertRedirect()->assertSessionMissing(PendingSocialIdentity::SESSION_KEY);

    $user = User::query()->sole();
    $this->assertAuthenticatedAs($user);

    expect($user->hasRole(RoleEnum::User->value))->toBeTrue()
        ->and(SocialAccount::query()->sole()->only(['user_id', 'provider', 'provider_user_id']))->toBe([
            'user_id' => $user->getKey(),
            'provider' => 'google',
            'provider_user_id' => 'sentinel-provider-id',
        ]);
});

it('creates an unlinked account without the token of the form', function (string $case): void {
    $token = ssuToken();

    if ($case === 'expired') {
        $this->travel(PendingSocialIdentity::LIFETIME_MINUTES + 1)->minutes();
    }

    if ($case === 'of an earlier form') {
        // Another trip replaced the identity: the first form's token is spent.
        ssuToken();
    }

    if ($case === 'of a switched-off provider') {
        $this->settings('social_login', ['google_enabled' => '0']);
    }

    $this->register(match ($case) {
        'missing' => null,
        'wrong' => 'synthetic-wrong-token',
        default => $token,
    })->assertRedirect()->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs(User::query()->sole());
    expect(SocialAccount::query()->count())->toBe(0);
})->with(['missing', 'wrong', 'expired', 'of an earlier form', 'of a switched-off provider']);

it('does not link a second account with a reused token', function (): void {
    $token = ssuToken();
    $this->register($token)->assertRedirect()->assertSessionHasNoErrors();
    auth()->guard()->logout();

    $this->register($token, 'grace@kit.test')->assertRedirect()->assertSessionHasNoErrors();

    expect(User::query()->count())->toBe(2)
        ->and(SocialAccount::query()->sole()->user_id)
        ->toBe(User::query()->where('email', 'ada@kit.test')->value('id'));
});

it('hands the pending identity out once', function (): void {
    // Over HTTP the sign-in listener drops it too, which would hide this.
    $session = session()->driver();
    PendingSocialIdentity::put($session, new SocialIdentityDTO('google', 'sentinel-provider-id', null, 'Ada', 'Lovelace'));
    $token = PendingSocialIdentity::forForm($session)['token'];

    expect(PendingSocialIdentity::claim($session, $token))->not->toBeNull()
        ->and(PendingSocialIdentity::claim($session, $token))->toBeNull();
});

it('forgets the pending identity when somebody signs in', function (): void {
    ssuToken();
    $this->linkedAccount($this->passkeyUser(), 'synthetic-other-id');

    $this->trip(['sub' => 'synthetic-other-id'] + SocialLoginHttpTestCase::PERSON)
        ->assertRedirect('/dashboard')
        ->assertSessionMissing(PendingSocialIdentity::SESSION_KEY);
});

it('refuses while registration is closed, the same way for a known and an unknown email', function (string $closedBy): void {
    if ($closedBy === 'setting') {
        $this->settings('auth', ['registration' => '0']);
    } else {
        config(['fortify.features' => array_values(array_diff((array) config('fortify.features'), [Features::registration()]))]);
    }

    $this->passkeyUser('known@kit.test');
    $answers = [];

    foreach (['known@kit.test', 'new@kit.test'] as $email) {
        $response = $this->trip(['email' => $email] + SocialLoginHttpTestCase::PERSON)
            ->assertRedirect(route('login'))
            ->assertSessionMissing(PendingSocialIdentity::SESSION_KEY);

        $answers[] = [$response->headers->get('Location'), session('status')];
    }

    expect($answers[0])->toBe($answers[1])
        ->and($answers[0][1])->toBe($this->message(SocialSignInAction::MESSAGE_UNKNOWN));

    $this->assertGuest();
    expect(SocialAccount::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(1);
})->with(['setting', 'feature']);

it('still asks the register form for the captcha', function (): void {
    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.secret_key' => 'synthetic-captcha-secret',
        'services.turnstile.verify_url' => 'https://captcha.test/siteverify',
    ]);
    Http::fake(['captcha.test/*' => Http::sequence()->push(['success' => false])->push(['success' => true])]);

    $token = ssuToken();

    // Without a captcha answer, and with a rejected one.
    $this->register($token)->assertSessionHasErrors('cf_turnstile_response');
    $this->register($token, extra: ['cf_turnstile_response' => 'synthetic-bad'])
        ->assertSessionHasErrors('cf_turnstile_response');

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);

    // The identity waited, so the solved captcha registers a linked account.
    $this->register($token, extra: ['cf_turnstile_response' => 'synthetic-good'])->assertSessionHasNoErrors();

    expect(SocialAccount::query()->sole()->user_id)->toBe(User::query()->sole()->getKey());
});
