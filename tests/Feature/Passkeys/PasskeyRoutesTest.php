<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\Features;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyRoutesTestCase;

require_once __DIR__.'/PasskeyRoutesTestCase.php';

uses(PasskeyRoutesTestCase::class);

class PasskeyCapableUser extends User implements PasskeyUser
{
    use PasskeyAuthenticatable;
}

/** @return list<string> */
function passkeyRouteNames(): array
{
    return array_values(array_filter(
        array_map(fn ($route) => (string) $route->getName(), Route::getRoutes()->getRoutes()),
        fn (string $name) => str_starts_with($name, 'passkey.'),
    ));
}

/** Boot again with a capable user model and the given stored setting. */
function bootWithPasskeySetting(?string $setting): void
{
    PasskeyRoutesTestCase::$userModel = PasskeyCapableUser::class;
    PasskeyRoutesTestCase::$setting = $setting;

    test()->refreshApplication();
}

/** Ask the login gate about a passkey whose owner is $user. */
function passkeyLoginAllowed(?User $user): bool
{
    return Passkeys::allowsLogin(request(), (new Passkey)->setRelation('user', $user));
}

function passkeyOwner(mixed $status): PasskeyCapableUser
{
    return (new PasskeyCapableUser)->forceFill(['id' => 1, 'status' => $status]);
}

it('registers no passkey route while the user model cannot own a passkey', function (): void {
    PasskeyRoutesTestCase::$setting = '1';
    $this->refreshApplication();

    expect(passkeyRouteNames())->toBe([])
        // Only passkeys are dropped: the rest of Fortify is still routed.
        ->and(Route::has('login.store'))->toBeTrue()
        ->and(config('fortify.features'))->toContain('registration', 'two-factor-authentication');

    $this->getJson('/passkeys/login/options')->assertNotFound();
});

it('routes passkeys once the model supports them and the setting is on', function (): void {
    bootWithPasskeySetting('1');

    expect(passkeyRouteNames())->toContain('passkey.login', 'passkey.store')
        ->and(Features::enabled(Features::passkeys()))->toBeTrue();
});

it('keeps passkeys off without a stored "1"', function (?string $setting): void {
    bootWithPasskeySetting($setting);

    expect(passkeyRouteNames())->toBe([])
        ->and(Features::enabled(Features::passkeys()))->toBeFalse()
        ->and(config('fortify.features'))->toContain('registration', 'reset-passwords', 'two-factor-authentication')
        ->and(Route::has('login.store'))->toBeTrue();
})->with([null, '0', '', 'true']);

it('keeps passkeys off when the settings store cannot be read', function (): void {
    PasskeyRoutesTestCase::$settingsTable = false;
    bootWithPasskeySetting('1');

    expect(passkeyRouteNames())->toBe([]);
});

it('adds passkeys back when the configured list lacks them', function (): void {
    PasskeyRoutesTestCase::$config = ['fortify.features' => ['registration']];
    bootWithPasskeySetting('1');

    expect(config('fortify.features'))->toBe(['registration', 'passkeys'])
        ->and(Route::has('passkey.login'))->toBeTrue();
});

it('reads no stored setting while the config cache is being built', function (): void {
    SettingService::withoutStoredSettings(fn () => bootWithPasskeySetting('1'));

    expect(config('fortify.features'))->not->toContain('passkeys');
});

it('throttles the passkey endpoints whatever the login throttle says', function (): void {
    PasskeyRoutesTestCase::$config = ['fortify.limiters' => ['login' => 'login-relaxed', 'passkeys' => null]];
    bootWithPasskeySetting('1');

    expect(Route::getRoutes()->getByName('passkey.login')->gatherMiddleware())->toContain('throttle:passkeys')
        ->and(Route::getRoutes()->getByName('passkey.confirm')->gatherMiddleware())->toContain('throttle:passkeys');

    $limits = RateLimiter::limiter('passkeys');

    $guest = $limits(Request::create('/'));
    $signedIn = Request::create('/');
    $signedIn->setUserResolver(fn () => passkeyOwner('active'));

    expect($guest)->toHaveCount(1)
        ->and($guest[0]->maxAttempts)->toBe(10)
        ->and($limits($signedIn))->toHaveCount(2)
        ->and($limits($signedIn)[1]->key)->toBe('user:1');
});

it('answers 429 to the eleventh passkey request of a minute', function (): void {
    bootWithPasskeySetting('1');
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    foreach (range(1, 10) as $ignored) {
        $this->getJson('/passkeys/login/options')->assertOk();
    }

    $this->getJson('/passkeys/login/options')->assertTooManyRequests();
});

it('keeps a limiter the app configured itself', function (): void {
    PasskeyRoutesTestCase::$config = ['fortify.limiters' => ['login' => null, 'passkeys' => 'strict']];
    bootWithPasskeySetting('1');

    expect(Route::getRoutes()->getByName('passkey.login')->gatherMiddleware())->toContain('throttle:strict');
});

it('lets only an active account sign in with a passkey', function (mixed $status, bool $allowed): void {
    bootWithPasskeySetting('1');

    expect(passkeyLoginAllowed(passkeyOwner($status)))->toBe($allowed);
})->with([
    ['active', true],
    ['inactive', false],
    ['banned', false],
    ['suspended', false],
    [null, false],
    [true, false],
]);

it('refuses a passkey whose owner is gone or has no status', function (): void {
    bootWithPasskeySetting('1');

    expect(passkeyLoginAllowed(null))->toBeFalse()
        ->and(passkeyLoginAllowed((new PasskeyCapableUser)->forceFill(['id' => 1])))->toBeFalse();
});

it('answers 404 on every passkey route once the feature goes off after the routes were built', function (Closure $switchOff): void {
    bootWithPasskeySetting('1');
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    $routes = array_map(fn (string $name) => Route::getRoutes()->getByName($name), passkeyRouteNames());
    $statuses = fn (): array => array_map(
        fn ($route): int => $this->json($route->methods()[0], str_replace('{passkey}', '1', $route->uri()))->status(),
        $routes,
    );

    expect($routes)->toHaveCount(7)
        ->and($statuses())->not->toContain(404);

    $switchOff();

    expect(array_unique($statuses()))->toBe([404]);
    // Only the passkey controllers are closed.
    $this->getJson('/user/confirmed-password-status')->assertUnauthorized();
})->with([
    'setting' => [fn () => DB::table('settings')->update(['value' => '0'])],
    'config' => [fn () => config(['fortify.features' => []])],
]);

it('sends a passkey login to the landing page the app set while booting', function (): void {
    bootWithPasskeySetting('1');

    expect(config('passkeys.redirect'))->toBe('/dashboard');
});
