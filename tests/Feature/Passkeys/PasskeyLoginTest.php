<?php

/*
|--------------------------------------------------------------------------
| Passkey sign-in over Fortify's real routes
|--------------------------------------------------------------------------
|
| Every refusal goes through the same helper that signs the active user in,
| and asserts the gate's own message: a malformed body or a lost challenge
| answers 422 too.
|
*/

use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;

require_once __DIR__.'/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

const PKL_REFUSED = 'Unable to sign in with this account.';

it('signs an active user in and redirects to fortify.home', function (): void {
    $user = $this->passkeyUser();

    $this->passkeySignIn($this->passkeyFor($user), json: false)
        ->assertRedirect(config('fortify.home'));

    expect(config('fortify.home'))->toBe('/dashboard');
    $this->assertAuthenticatedAs($user, 'web');
});

it('answers 422 to an inactive user and keeps them a guest', function (): void {
    $user = $this->passkeyUser(status: 'inactive');
    $passkey = $this->passkeyFor($user);

    // The owner resolves to this account, so the refusal is about its status.
    expect($passkey->user?->getKey())->toBe($user->getKey());

    $this->passkeySignIn($passkey)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['credential' => PKL_REFUSED]);

    $this->assertGuest('web');
});

it('answers 404 while the feature is off', function (): void {
    $this->reboot(passkeys: '0');

    $this->getJson('/passkeys/login/options')->assertNotFound();
    $this->postJson('/passkeys/login')->assertNotFound();
});

it('answers 429 with the login throttle switched off', function (): void {
    $this->reboot(loginThrottleOff: true);

    // Proof that the stored switch reached Fortify.
    expect(config('fortify.limiters.login'))->toBe('login-relaxed');

    $passkey = $this->passkeyFor($this->passkeyUser(status: 'inactive'));

    // Ten requests a minute per address: five options + five sign-ins.
    foreach (range(1, 5) as $ignored) {
        $this->passkeySignIn($passkey)->assertUnprocessable();
    }

    $this->postJson('/passkeys/login')->assertTooManyRequests();
    $this->getJson('/passkeys/login/options')->assertTooManyRequests();
});
