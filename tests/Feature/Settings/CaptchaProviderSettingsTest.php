<?php

/*
|--------------------------------------------------------------------------
| Settings — CAPTCHA provider write path (turnstile group)
|--------------------------------------------------------------------------
|
| The admin picks Turnstile or Google reCAPTCHA v2; the choice is stored as
| `turnstile.provider`. Switching provider is the dangerous moment: the stored
| site/secret keys belong to the OTHER provider, and keeping either one makes
| every verification fail — nobody, admins included, can log in again. So a
| switch requires a fresh secret AND a site key that differs from the current
| effective one, whatever `enabled` says.
|
| Exercised the way the controller does (SettingsController::updateTurnstile):
| request rules → validated() → TurnstileSettingsDTO → UpdateSettingsAction,
| then read back through SettingsDefaultsQuery (the settings page payload).
| Helpers are prefixed `cps*` — Pest hoists file functions to global scope.
|
*/

use App\Models\Setting;
use Illuminate\Support\Facades\Validator;
use Lvntr\StarterKit\Domain\Setting\Actions\UpdateSettingsAction;
use Lvntr\StarterKit\Domain\Setting\DTOs\TurnstileSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\Queries\SettingsDefaultsQuery;
use Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateTurnstileSettingsRequest;
use Lvntr\StarterKit\Support\CaptchaProvider;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;

if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

/**
 * Validate a payload against the request's rules, built from that payload.
 *
 * @param  array<string, mixed>  $data
 */
function cpsValidator(array $data): Illuminate\Contracts\Validation\Validator
{
    $request = UpdateTurnstileSettingsRequest::create('/admin/settings/turnstile', 'PUT', $data);

    return Validator::make($data, $request->rules());
}

/**
 * Validate then persist exactly like SettingsController::updateTurnstile().
 *
 * @param  array<string, mixed>  $data
 */
function cpsSubmit(array $data): void
{
    $validated = cpsValidator($data)->validate();

    app(UpdateSettingsAction::class)->execute('turnstile', TurnstileSettingsDTO::fromArray($validated));
}

beforeEach(function (): void {
    config([
        'services.turnstile.provider' => null,
        'services.turnstile.site_key' => null,
        'services.turnstile.secret_key' => null,
    ]);

    // An installed Turnstile setup: stored provider, site key and secret.
    Setting::setGroup('turnstile', [
        'enabled' => '1',
        'provider' => CaptchaProvider::TURNSTILE,
        'site_key' => 'cf-site-key',
        'secret_key' => 'cf-secret-key',
    ]);
});

it('rejects a provider outside the allowed list', function (): void {
    $validator = cpsValidator([
        'enabled' => true,
        'provider' => 'hcaptcha',
        'site_key' => 'new-site',
        'secret_key' => 'new-secret',
    ]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe(['provider']);
});

it('requires a new secret when switching provider', function (bool $enabled): void {
    $validator = cpsValidator([
        'enabled' => $enabled,
        'provider' => CaptchaProvider::RECAPTCHA,
        'site_key' => 'google-site-key',
        'secret_key' => null,
    ]);

    expect($validator->errors()->keys())->toBe(['secret_key']);
})->with(['enabled' => [true], 'disabled' => [false]]);

it('requires a site key when switching provider', function (bool $enabled): void {
    $validator = cpsValidator([
        'enabled' => $enabled,
        'provider' => CaptchaProvider::RECAPTCHA,
        'site_key' => null,
        'secret_key' => 'google-secret-key',
    ]);

    expect($validator->errors()->keys())->toBe(['site_key']);
})->with(['enabled' => [true], 'disabled' => [false]]);

it('rejects the stored site key when switching provider', function (bool $enabled): void {
    $validator = cpsValidator([
        'enabled' => $enabled,
        'provider' => CaptchaProvider::RECAPTCHA,
        'site_key' => 'cf-site-key',
        'secret_key' => 'google-secret-key',
    ]);

    expect($validator->errors()->keys())->toBe(['site_key']);
})->with(['enabled' => [true], 'disabled' => [false]]);

it('rejects the config-only site key when switching provider', function (bool $enabled): void {
    // No stored site key: the effective one comes from .env/config.
    Setting::setGroup('turnstile', ['site_key' => null]);
    config(['services.turnstile.site_key' => 'env-cf-site-key']);

    $validator = cpsValidator([
        'enabled' => $enabled,
        'provider' => CaptchaProvider::RECAPTCHA,
        'site_key' => 'env-cf-site-key',
        'secret_key' => 'google-secret-key',
    ]);

    expect($validator->errors()->keys())->toBe(['site_key']);
})->with(['enabled' => [true], 'disabled' => [false]]);

it('keeps the existing rules when the provider does not change', function (): void {
    $sameProvider = cpsValidator([
        'enabled' => false,
        'provider' => CaptchaProvider::TURNSTILE,
        'site_key' => null,
        'secret_key' => null,
    ]);

    $noProvider = cpsValidator([
        'enabled' => true,
        'site_key' => 'cf-site-key',
        'secret_key' => null,
    ]);

    expect($sameProvider->passes())->toBeTrue()
        ->and($noProvider->passes())->toBeTrue();
});

it('stores the new provider and an encrypted secret that never reaches the page payload', function (): void {
    $secret = 'google-secret-plaintext-value';

    cpsSubmit([
        'enabled' => true,
        'provider' => CaptchaProvider::RECAPTCHA,
        'site_key' => 'google-site-key',
        'secret_key' => $secret,
    ]);

    $providerRow = TestSetting::query()->where('group', 'turnstile')->where('key', 'provider')->firstOrFail();
    $secretRow = TestSetting::query()->where('group', 'turnstile')->where('key', 'secret_key')->firstOrFail();

    expect($providerRow->value)->toBe(CaptchaProvider::RECAPTCHA)
        ->and($secretRow->encrypted)->toBeTrue()
        ->and($secretRow->value)->not->toBe($secret)
        ->and($secretRow->value)->not->toContain($secret)
        ->and(CaptchaProvider::current())->toBe(CaptchaProvider::RECAPTCHA);

    $payload = app(SettingsDefaultsQuery::class)->turnstile();

    expect($payload['provider'])->toBe(CaptchaProvider::RECAPTCHA)
        ->and($payload['site_key'])->toBe('google-site-key')
        ->and($payload['secret_key'])->toBeNull()
        ->and($payload['secret_key_is_set'])->toBeTrue()
        ->and(json_encode($payload))->not->toContain($secret);
});

it('leaves the stored provider untouched when the request omits it', function (): void {
    Setting::setGroup('turnstile', ['provider' => CaptchaProvider::RECAPTCHA, 'site_key' => 'google-site-key']);

    cpsSubmit([
        'enabled' => true,
        'site_key' => 'google-site-key',
        'secret_key' => null,
    ]);

    expect(Setting::getValue('turnstile.provider'))->toBe(CaptchaProvider::RECAPTCHA)
        ->and(app(SettingsDefaultsQuery::class)->turnstile()['provider'])->toBe(CaptchaProvider::RECAPTCHA);
});

it('lets a stored provider row win over config in both directions', function (string $stored, string $configured): void {
    Setting::setGroup('turnstile', ['provider' => $stored]);
    config(['services.turnstile.provider' => $configured]);

    expect(CaptchaProvider::current())->toBe($stored)
        ->and(app(SettingsDefaultsQuery::class)->turnstile()['provider'])->toBe($stored);
})->with([
    'stored recaptcha over config turnstile' => [CaptchaProvider::RECAPTCHA, CaptchaProvider::TURNSTILE],
    'stored turnstile over config recaptcha' => [CaptchaProvider::TURNSTILE, CaptchaProvider::RECAPTCHA],
]);

it('always exposes a provider string on the settings page payload', function (): void {
    Setting::setGroup('turnstile', ['provider' => null]);

    expect(app(SettingsDefaultsQuery::class)->turnstile()['provider'])->toBe(CaptchaProvider::TURNSTILE);
});
