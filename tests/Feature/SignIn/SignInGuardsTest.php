<?php

/*
|--------------------------------------------------------------------------
| Sign-in guards over HTTP
|--------------------------------------------------------------------------
|
| Fortify's and Passport's real routes with the shipped FortifyServiceProvider:
| attempt limits, the cookie-token route, a login that waits for its two-factor
| code while the password changes, and the hourly limit on routes that send mail.
|
*/

use App\Actions\Fortify\ValidateTurnstile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passport\PassportServiceProvider;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Tests\Feature\SocialLogin\SocialLoginHttpTestCase;

require_once dirname(__DIR__).'/SocialLogin/SocialLoginHttpTestCase.php';

if (! class_exists(ValidateTurnstile::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Actions/Fortify/ValidateTurnstile.php';
}

abstract class SignInGuardsTestCase extends SocialLoginHttpTestCase
{
    protected function getPackageProviders($app): array
    {
        return [PassportServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    /** Statuses of `$times` equal JSON posts. @return list<int> */
    public function statuses(string $uri, array $data, int $times, string $ip = '192.0.2.10'): array
    {
        return array_map(
            fn (): int => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson($uri, $data)->getStatusCode(),
            range(1, $times),
        );
    }

    public function twoFactorUser(): User
    {
        $user = $this->passkeyUser('ada@kit.test');
        $user->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) json_encode(['synthetic-recovery-code'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $user;
    }
}

uses(SignInGuardsTestCase::class);

it('limits wrong passwords and wrong two-factor codes', function (): void {
    expect(config('fortify.limiters.login'))->toBe('login')
        ->and(config('fortify.limiters.two-factor'))->toBe('two-factor');

    $user = $this->twoFactorUser();
    $this->postJson('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk()->assertJson(['two_factor' => true]);

    expect($this->statuses('/two-factor-challenge', ['code' => 'abcdef'], 7))->toContain(429)
        ->and($this->statuses('/login', ['email' => $user->email, 'password' => 'wrong'], 7))->toContain(429);
});

it('leaves limiter names the app configured alone', function (): void {
    self::$config = ['fortify.limiters' => ['login' => 'own-login', 'two-factor' => 'own-code']];
    $this->reboot();

    expect(config('fortify.limiters.login'))->toBe('own-login')
        ->and(config('fortify.limiters.two-factor'))->toBe('own-code');
});

it('serves the cookie-token route only when the app turns it on', function (): void {
    $this->actingAs($this->passkeyUser())->postJson('/oauth/token/refresh')
        ->assertNotFound()->assertCookieMissing('laravel_token');

    config(['starter-kit.passport.cookie_refresh' => true]);

    $this->postJson('/oauth/token/refresh')->assertOk()->assertCookie('laravel_token');
});

it('ends a login that waits for its code when the password changes', function (bool $changed): void {
    $user = $this->twoFactorUser();
    $this->postJson('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();

    if ($changed) {
        $user->fresh()->forceFill(['password' => 'Another-Password-2!'])->save();
    }

    $response = $this->postJson('/two-factor-challenge', ['recovery_code' => 'synthetic-recovery-code']);

    if ($changed) {
        $response->assertUnprocessable();
        $this->assertGuest();
        expect($user->fresh()->recoveryCodes())->toBe(['synthetic-recovery-code']);
    } else {
        $response->assertNoContent();
        $this->assertAuthenticatedAs($user);
    }
})->with(['password kept' => false, 'password changed' => true]);

it('gives one address a fifth of the hourly mail limit', function (): void {
    config(['mail.send_limit' => 15]);
    $reset = ['email' => $this->passkeyUser()->email];

    $statuses = $this->statuses('/forgot-password', $reset, 4);

    expect(array_slice($statuses, 0, 3))->not->toContain(429)
        ->and($statuses[3])->toBe(429)
        // Another address is not affected, the same account included.
        ->and($this->statuses('/forgot-password', $reset, 1, '192.0.2.20'))->not->toContain(429);

    $this->travel(61)->minutes();
    expect($this->statuses('/forgot-password', $reset, 1))->not->toContain(429);
});

it('does not limit mail routes without a send limit', function (): void {
    config(['mail.send_limit' => 0]);

    expect($this->statuses('/forgot-password', ['email' => 'nobody@kit.test'], 12))->not->toContain(429);
});

it('counts a registration only while it sends mail', function (bool $verification): void {
    config(['mail.send_limit' => 5, 'fortify.features' => [Features::registration(), ...($verification ? [Features::emailVerification()] : [])]]);

    $statuses = array_map(function (int $i): int {
        $status = $this->register(null, "ada{$i}@kit.test")->getStatusCode();
        auth()->guard('web')->logout();

        return $status;
    }, [1, 2]);

    expect($statuses)->toBe($verification ? [302, 429] : [302, 302]);
})->with(['verification on' => true, 'verification off' => false]);

it('limits the resend of the verification mail too', function (): void {
    $route = (new RoutingRoute(['POST'], '/email/verification-notification', fn () => 'ok'))->name('verification.send');
    event(new RouteMatched($route, Request::create('/', 'POST')));

    expect($route->middleware())->toContain('throttle:mail-trigger');
});

it('counts an API registration in the same mail budget', function (bool $verification): void {
    config(['mail.send_limit' => 5, 'fortify.features' => $verification ? [Features::emailVerification()] : []]);
    Route::post('/api/v1/auth/register', fn () => 'ok')->name('api.v1.auth.register');

    expect($this->statuses('/api/v1/auth/register', [], 2))->toBe($verification ? [200, 429] : [200, 200]);
})->with(['verification on' => true, 'verification off' => false]);

it('counts login attempts by the username column Fortify signs in with', function (): void {
    $user = $this->passkeyUser('ada@kit.test');
    config(['fortify.username' => 'first_name']);
    // The package's own limiter: the published provider declares the name again.
    (new ReflectionMethod(StarterKitServiceProvider::class, 'configureRateLimiting'))
        ->invoke(app()->getProvider(StarterKitServiceProvider::class));

    $limits = RateLimiter::limiter('login')(Request::create('/login', 'POST', ['first_name' => $user->first_name]));

    expect(end($limits)->key)->toBe('email:user:'.$user->getKey());
});
