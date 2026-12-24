<?php

/*
|--------------------------------------------------------------------------
| Who a provider account may sign in, and what the session looks like after
|--------------------------------------------------------------------------
*/

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Socialite\Two\InvalidStateException;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\ReadSocialIdentityAction;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\SocialSignInAction;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Lvntr\StarterKit\Domain\SocialLogin\SocialTwoFactorChallenge;
use Lvntr\StarterKit\Tests\Feature\SocialLogin\SocialLoginHttpTestCase;

require_once __DIR__.'/SocialLoginHttpTestCase.php';

uses(SocialLoginHttpTestCase::class);

function ssiConfirmTwoFactor(User $user): void
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('synthetic-secret'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) json_encode(['synthetic-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
}

it('signs a linked active user in with a new session id', function (): void {
    $user = $this->passkeyUser();
    $this->linkedAccount($user);
    $consent = $this->consent();
    $sessionId = $this->keepSessionCookie();

    // A request that does not sign in keeps the id, so the change below is the sign-in's.
    $this->socialProp('/login');
    expect(session()->getId())->toBe($sessionId);

    $this->queueAnswers();
    $this->get($this->callbackPath($consent))->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($sessionId);
});

it('sends the verifier of the challenge it showed the provider', function (): void {
    $this->linkedAccount($this->passkeyUser());
    $consent = $this->consent();
    $sent = $this->consentQuery($consent);
    $this->queueAnswers();

    $this->get($this->callbackPath($consent))->assertRedirect('/dashboard');

    parse_str((string) $this->socialite()->history[0]['request']->getBody(), $exchange);

    expect($sent['code_challenge_method'])->toBe('S256')
        ->and($exchange)->toHaveKey('code_verifier')
        ->and(rtrim(strtr(base64_encode(hash('sha256', $exchange['code_verifier'], true)), '+/', '-_'), '='))
        ->toBe($sent['code_challenge']);
});

it('refuses a linked user who may not sign in, before the second factor', function (string $state): void {
    $user = $this->passkeyUser();
    ssiConfirmTwoFactor($user);
    $account = $this->linkedAccount($user);

    // Written past the model: deleting through it would remove the link and test nothing.
    DB::table('users')->where('id', $user->getKey())->update(
        $state === 'deleted' ? ['deleted_at' => now()] : ['status' => $state],
    );

    $this->trip()
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', $this->message(SocialSignInAction::MESSAGE_INACTIVE))
        ->assertSessionMissing('login.id')
        ->assertSessionMissing(PendingSocialIdentity::SESSION_KEY);

    $this->assertGuest();
    expect($account->refresh()->last_used_at)->toBeNull();
})->with(['inactive', 'banned', 'deleted']);

it('sends a confirmed two-factor user to the challenge, still a guest', function (): void {
    $user = $this->passkeyUser();
    ssiConfirmTwoFactor($user);
    $this->linkedAccount($user);

    $this->trip()
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', $user->getKey());

    $this->assertGuest();
});

it('finishes the challenge only while the link that opened it still admits the user', function (string $case, bool $admitted): void {
    $user = $this->passkeyUser();
    ssiConfirmTwoFactor($user);
    $account = $this->linkedAccount($user);
    $this->trip()->assertRedirect(route('two-factor.login'));

    match ($case) {
        'unchanged' => null,
        'unlinked' => $account->deleteQuietly(),
        'switched off' => $this->settings('social_login', ['google_enabled' => '0']),
        'deactivated' => DB::table('users')->update(['status' => 'inactive']),
    };

    $response = $this->post('/two-factor-challenge', ['recovery_code' => 'synthetic-recovery-code'])
        ->assertSessionMissing(SocialTwoFactorChallenge::SESSION_KEY);

    if ($admitted) {
        $this->assertAuthenticatedAs($user);

        return;
    }

    $response->assertRedirect(route('login'))
        ->assertSessionHas('status', $this->message(ReadSocialIdentityAction::MESSAGE_FAILED))
        ->assertSessionMissing('login.id');
    $this->assertGuest();
    // The refused try did not use the recovery code up.
    expect($user->fresh()->recoveryCodes())->toContain('synthetic-recovery-code');
})->with([
    'unchanged' => ['unchanged', true],
    'unlinked' => ['unlinked', false],
    'provider switched off' => ['switched off', false],
    'user deactivated' => ['deactivated', false],
]);

it('does not hold a later password sign-in to an abandoned provider challenge', function (): void {
    $user = $this->passkeyUser();
    ssiConfirmTwoFactor($user);
    $this->linkedAccount($user);
    $this->trip()->assertSessionHas(SocialTwoFactorChallenge::SESSION_KEY);

    event(new TwoFactorAuthenticationChallenged($user));

    expect(session()->has(SocialTwoFactorChallenge::SESSION_KEY))->toBeFalse();
});

it('ignores a leftover secret while two-factor is switched off', function (): void {
    $user = $this->passkeyUser();
    ssiConfirmTwoFactor($user);
    $this->linkedAccount($user);
    config(['fortify.features' => array_values(array_diff(
        (array) config('fortify.features'),
        [Features::twoFactorAuthentication()],
    ))]);

    $this->trip()->assertRedirect('/dashboard')->assertSessionMissing('login.id');

    $this->assertAuthenticatedAs($user);
});

it('gives no remembered session for ?remember=1', function (): void {
    $user = $this->passkeyUser();
    $this->linkedAccount($user);

    $this->trip(query: ['remember' => '1'])
        ->assertRedirect('/dashboard')
        ->assertCookieMissing(auth()->guard()->getRecallerName());

    $this->assertAuthenticatedAs($user);
});

it('gives no remembered session for ?remember=1 after the two-factor challenge', function (): void {
    $user = $this->passkeyUser();
    ssiConfirmTwoFactor($user);
    $this->linkedAccount($user);

    $this->trip(query: ['remember' => '1'])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.remember', false);

    $this->post('/two-factor-challenge', ['recovery_code' => 'synthetic-recovery-code'])
        ->assertRedirect('/dashboard')
        ->assertCookieMissing(auth()->guard()->getRecallerName());

    $this->assertAuthenticatedAs($user);
});

// ── An email from a provider selects nobody ─────────────────────────────────

it('never signs in or links by the email of an existing user', function (): void {
    $user = $this->passkeyUser('ada@google.test');

    $this->trip()->assertRedirect(route('register'));

    $this->assertGuest();
    expect(SocialAccount::query()->count())->toBe(0);

    // Sending the form with that address creates nothing and links nothing.
    $token = $this->socialProp('/register')['pending']['token'];
    $this->register($token, 'ada@google.test')->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(SocialAccount::query()->count())->toBe(0)
        ->and(User::query()->pluck('id')->all())->toBe([$user->getKey()]);
});

// ── State ───────────────────────────────────────────────────────────────────

it('refuses a callback whose state is not the one it sent', function (array $query): void {
    $this->linkedAccount($this->passkeyUser());
    $consent = $this->consent();
    $this->queueAnswers();

    $this->get('/auth/google/callback?'.http_build_query($query + ['code' => 'sentinel-code']))
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', $this->message(ReadSocialIdentityAction::MESSAGE_FAILED));

    $this->assertGuest();
    expect($this->failureCauses())->toBe([InvalidStateException::class])
        ->and($this->answersLeft())->toBe(2)
        // The attempt used the state up: the right one is too late now.
        ->and(session()->has('state'))->toBeFalse();

    $this->get($this->callbackPath($consent))->assertRedirect(route('login'));
    $this->assertGuest();
    expect($this->answersLeft())->toBe(2);
})->with([
    'wrong' => [['state' => 'synthetic-wrong-state']],
    'empty' => [['state' => '']],
    'missing' => [[]],
]);

it('refuses a replayed callback', function (): void {
    $user = $this->passkeyUser();
    $this->linkedAccount($user);
    $callback = $this->callbackPath($this->consent());
    $this->queueAnswers();
    $this->get($callback)->assertRedirect('/dashboard');
    auth()->guard()->logout();

    $this->queueAnswers();
    $this->get($callback)
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', $this->message(ReadSocialIdentityAction::MESSAGE_FAILED));

    $this->assertGuest();
    expect($this->failureCauses())->toBe([InvalidStateException::class])
        ->and($this->answersLeft())->toBe(2);
});

// ── A provider that is switched off ─────────────────────────────────────────

it('is gone for a switched-off provider, except for unlinking', function (): void {
    $user = $this->passkeyUser();
    $this->linkedAccount($user);
    // Left for the provider before it was switched off.
    $callback = $this->callbackPath($this->consent());
    $this->queueAnswers();
    $this->settings('social_login', ['google_enabled' => '0']);

    $this->get('/auth/google/redirect')->assertNotFound();
    $this->get($callback)->assertNotFound();
    $this->assertGuest();
    expect($this->answersLeft())->toBe(2);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    $this->postJson('/auth/google/link')->assertNotFound();
    $this->deleteJson('/auth/google/link')->assertNoContent();

    expect(SocialAccount::query()->count())->toBe(0);
});

// ── Limiter ─────────────────────────────────────────────────────────────────

it('keeps its own limit while the login throttle is switched off', function (string $endpoint): void {
    $this->reboot(loginThrottleOff: true);
    // The settings bridge did run, so this is the relaxed boot.
    expect(config('fortify.limiters.login'))->toBe('login-relaxed');

    $call = match ($endpoint) {
        'redirect' => fn () => $this->get('/auth/google/redirect'),
        'callback' => fn () => $this->get('/auth/google/callback?error=access_denied'),
        'link' => fn () => $this->postJson('/auth/google/link'),
    };

    if ($endpoint === 'link') {
        $this->actingAs($this->passkeyUser())->withSession(['auth.password_confirmed_at' => time()]);
    }

    foreach (range(1, 10) as $attempt) {
        expect($call()->getStatusCode())->toBeIn([200, 302]);
    }

    $call()->assertTooManyRequests();
})->with(['redirect', 'callback', 'link']);
