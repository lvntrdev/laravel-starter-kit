<?php

/*
|--------------------------------------------------------------------------
| CAPTCHA provider switch — Turnstile (default) or Google reCAPTCHA v2
|--------------------------------------------------------------------------
|
| CaptchaProvider::current() is the single server-side decision: settings row
| `turnstile.provider` → config `services.turnstile.provider` → 'turnstile'.
| Everything that verifies or allows a CAPTCHA reads it:
|
|   RULE  — TurnstileRule (and so the `turnstile` middleware alias) posts the
|           token to Google's siteverify when the provider is `recaptcha`,
|           Cloudflare's otherwise. The request can NEVER pick the provider:
|           an attacker choosing the verifier is a CAPTCHA bypass.
|   CSP   — SecurityHeaders adds Google's reCAPTCHA origins only while CAPTCHA
|           is enabled AND the provider is `recaptcha`. Every other case must
|           stay byte-for-byte today's header (see CspNonceTest).
|   PROP  — the `captchaProvider` Inertia shared prop, always a VALUES member.
|
| Runs on the DB-less TestCase: no `settings` table exists, so the real
| settings read throws and falls through to config — exactly the path the
| "never throws" contract protects. Settings precedence is driven by binding a
| SettingService double. Helper names are prefixed `rcp*` because Pest hoists
| test-file functions to global scope (sk*, csp*, securityHeaders* are taken).
|
*/

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Lvntr\StarterKit\Bootstrap;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Http\Middleware\SecurityHeaders;
use Lvntr\StarterKit\Http\Middleware\ValidateTurnstile;
use Lvntr\StarterKit\Support\CaptchaProvider;

const RCP_GOOGLE_VERIFY = 'https://www.google.com/recaptcha/api/siteverify';
const RCP_CLOUDFLARE_VERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

/**
 * Today's header with the nonce flag off. Mirrors the literal CspNonceTest
 * pins — Turnstile mode must keep emitting exactly this.
 */
const RCP_TODAY_CSP =
    "default-src 'self'; ".
    "base-uri 'self'; ".
    "frame-ancestors 'self'; ".
    "object-src 'none'; ".
    "form-action 'self'; ".
    "img-src 'self' data: blob:; ".
    "media-src 'self' data: blob:; ".
    "font-src 'self' data:; ".
    "style-src 'self' 'unsafe-inline'; ".
    "script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com; ".
    "connect-src 'self' https://challenges.cloudflare.com; ".
    'frame-src https://challenges.cloudflare.com https://www.youtube-nocookie.com';

/**
 * Stand-in for the account-creating tail the `turnstile` middleware protects.
 */
final class RecaptchaProviderProbe
{
    public static int $reached = 0;

    /** @var list<string> */
    public static array $settingsReads = [];
}

/**
 * The class the kit's own bootstrap binds to the `turnstile` alias.
 */
function rcpTurnstileAlias(): string
{
    $middleware = new Middleware;

    Bootstrap::middleware($middleware);

    $aliases = $middleware->getMiddlewareAliases();

    expect($aliases)->toHaveKey('turnstile');

    return $aliases['turnstile'];
}

/**
 * A probe endpoint behind the real `turnstile` alias.
 */
function rcpRegisterProbe(): void
{
    Route::aliasMiddleware('turnstile', rcpTurnstileAlias());

    Route::middleware(['turnstile'])->post('/rcp-register-probe', function (): string {
        RecaptchaProviderProbe::$reached++;

        return 'created';
    });

    Route::getRoutes()->refreshNameLookups();
}

/**
 * Bind a SettingService double whose `turnstile.provider` row holds $value
 * (a Throwable is thrown instead). Every read is recorded.
 */
function rcpBindSettings(mixed $value): void
{
    app()->instance(SettingService::class, new class($value) extends SettingService
    {
        public function __construct(private readonly mixed $stub)
        {
            parent::__construct();
        }

        public function getValue(string $path, mixed $default = null): mixed
        {
            RecaptchaProviderProbe::$settingsReads[] = $path;

            if ($this->stub instanceof Throwable) {
                throw $this->stub;
            }

            return $path === 'turnstile.provider' ? $this->stub : $default;
        }
    });
}

/**
 * Deterministic policy: storage-origin derivation neutralised.
 */
function rcpIsolateOrigins(): void
{
    config([
        'media-library.disk_name' => 'public',
        'filesystems.disks.public' => ['driver' => 'local'],
        'starter-kit.security.csp_extra_origins' => [],
    ]);
}

function rcpCsp(): string
{
    $response = (new SecurityHeaders)->handle(
        Request::create('https://app.example.test/login'),
        fn (): Response => new Response('ok'),
    );

    return (string) $response->headers->get('Content-Security-Policy');
}

/**
 * The single `name ...` directive out of a policy string, or '' when absent.
 */
function rcpDirective(string $policy, string $name): string
{
    foreach (explode('; ', $policy) as $directive) {
        if (str_starts_with($directive, $name.' ')) {
            return $directive;
        }
    }

    return '';
}

/**
 * Nonce-mode policy with the per-request nonce swapped for a fixed marker, so
 * the whole literal can be compared.
 */
function rcpNormalizedNonceCsp(): string
{
    return (string) preg_replace("#'nonce-[A-Za-z0-9]{40}'#", "'nonce-X'", rcpCsp());
}

beforeEach(function (): void {
    RecaptchaProviderProbe::$reached = 0;
    RecaptchaProviderProbe::$settingsReads = [];

    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.provider' => null,
        'services.turnstile.site_key' => 'SYNTHETIC-PLACEHOLDER-site-key',
        'services.turnstile.secret_key' => 'SYNTHETIC-PLACEHOLDER-secret-key',
        'services.turnstile.verify_url' => RCP_CLOUDFLARE_VERIFY,
    ]);

    // An unmatched fake would otherwise hit the real network — and the rule's
    // catch would turn a wrong-host call into a plain "failed".
    Http::preventStrayRequests();
});

// ──────────────────────────────────────────────────────────────────────────────
// 1. Verification endpoint follows the server-side provider
// ──────────────────────────────────────────────────────────────────────────────

it('runs the package middleware behind the turnstile alias', function (): void {
    expect(rcpTurnstileAlias())->toBe(ValidateTurnstile::class);
});

it('(a) posts exactly once to Google with the secret and token when the provider is recaptcha', function (): void {
    config(['services.turnstile.provider' => 'recaptcha']);
    Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
    rcpRegisterProbe();

    $this->postJson('/rcp-register-probe', ['cf_turnstile_response' => 'SYNTHETIC-PLACEHOLDER-token'])
        ->assertOk();

    expect(RecaptchaProviderProbe::$reached)->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
        && $request->url() === RCP_GOOGLE_VERIFY
        && $request['secret'] === 'SYNTHETIC-PLACEHOLDER-secret-key'
        && $request['response'] === 'SYNTHETIC-PLACEHOLDER-token');
    Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'challenges.cloudflare.com'));
});

it('(b) rejects an omitted or empty token in recaptcha mode without any HTTP call', function (array $payload): void {
    config(['services.turnstile.provider' => 'recaptcha']);
    Http::fake();
    rcpRegisterProbe();

    $this->postJson('/rcp-register-probe', $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors('cf_turnstile_response');

    expect(RecaptchaProviderProbe::$reached)->toBe(0);
    Http::assertNothingSent();
})->with([
    'omitted' => [['email' => 'ada@example.test']],
    'empty' => [['cf_turnstile_response' => '']],
]);

it('(c) rejects a token Google refuses', function (): void {
    config(['services.turnstile.provider' => 'recaptcha']);
    Http::fake(['www.google.com/recaptcha/api/siteverify' => Http::response([
        'success' => false,
        'error-codes' => ['invalid-input-response'],
    ])]);
    rcpRegisterProbe();

    $this->postJson('/rcp-register-probe', ['cf_turnstile_response' => 'SYNTHETIC-PLACEHOLDER-token'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('cf_turnstile_response');

    expect(RecaptchaProviderProbe::$reached)->toBe(0);
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === RCP_GOOGLE_VERIFY);
});

it('(d) keeps verifying against Cloudflare when no provider is configured', function (): void {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    rcpRegisterProbe();

    $this->postJson('/rcp-register-probe', ['cf_turnstile_response' => 'SYNTHETIC-PLACEHOLDER-token'])
        ->assertOk();

    expect(RecaptchaProviderProbe::$reached)->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === RCP_CLOUDFLARE_VERIFY
        && $request['secret'] === 'SYNTHETIC-PLACEHOLDER-secret-key'
        && $request['response'] === 'SYNTHETIC-PLACEHOLDER-token');
    Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'google.com'));
});

it('never lets the request pick the verifier', function (?string $configured, string $expectedUrl, string $fakeHost): void {
    config(['services.turnstile.provider' => $configured]);
    Http::fake([$fakeHost => Http::response(['success' => true])]);
    rcpRegisterProbe();

    $this->postJson('/rcp-register-probe', [
        'cf_turnstile_response' => 'SYNTHETIC-PLACEHOLDER-token',
        'g-recaptcha-response' => 'SYNTHETIC-PLACEHOLDER-token',
        'provider' => $configured === 'recaptcha' ? 'turnstile' : 'recaptcha',
        'captchaProvider' => $configured === 'recaptcha' ? 'turnstile' : 'recaptcha',
    ])->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === $expectedUrl);
})->with([
    'server turnstile, client asks recaptcha' => [null, RCP_CLOUDFLARE_VERIFY, 'challenges.cloudflare.com/*'],
    'server recaptcha, client asks turnstile' => ['recaptcha', RCP_GOOGLE_VERIFY, 'www.google.com/recaptcha/*'],
]);

// ──────────────────────────────────────────────────────────────────────────────
// 2. Resolution: settings → config → turnstile, never throws
// ──────────────────────────────────────────────────────────────────────────────

it('(e) resolves an unknown or malformed provider value to turnstile', function (mixed $value): void {
    config(['services.turnstile.provider' => $value]);

    expect(CaptchaProvider::current())->toBe(CaptchaProvider::TURNSTILE);
})->with([
    'unknown name' => ['hcaptcha'],
    'wrong case' => ['RECAPTCHA'],
    'padded' => [' recaptcha'],
    'bool true' => [true],
    'int' => [1],
    'array' => [['recaptcha']],
    'empty string' => [''],
]);

it('(e) verifies an unknown provider value against Cloudflare', function (): void {
    config(['services.turnstile.provider' => 'hcaptcha']);
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    rcpRegisterProbe();

    $this->postJson('/rcp-register-probe', ['cf_turnstile_response' => 'SYNTHETIC-PLACEHOLDER-token'])
        ->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === RCP_CLOUDFLARE_VERIFY);
});

it('falls through to config when the settings table is missing, without throwing', function (): void {
    // No binding: the real SettingService hits the DB-less connection — and
    // that read really throws, so this exercises the catch, not a null row.
    config(['services.turnstile.provider' => 'recaptcha']);

    expect(fn () => app(SettingService::class)->getValue('turnstile.provider'))->toThrow(QueryException::class);

    expect(CaptchaProvider::current())->toBe(CaptchaProvider::RECAPTCHA);
});

it('prefers the settings row over config', function (string $row, string $configured): void {
    rcpBindSettings($row);
    config(['services.turnstile.provider' => $configured]);

    expect(CaptchaProvider::current())->toBe($row);
})->with([
    'row recaptcha, config turnstile' => ['recaptcha', 'turnstile'],
    'row turnstile, config recaptcha' => ['turnstile', 'recaptcha'],
]);

it('treats a null or empty settings row as unset and uses config', function (?string $row): void {
    rcpBindSettings($row);
    config(['services.turnstile.provider' => 'recaptcha']);

    expect(CaptchaProvider::current())->toBe(CaptchaProvider::RECAPTCHA);
})->with(['null' => [null], 'empty' => ['']]);

it('resolves an invalid settings row to turnstile even when config says recaptcha', function (): void {
    rcpBindSettings('hcaptcha');
    config(['services.turnstile.provider' => 'recaptcha']);

    expect(CaptchaProvider::current())->toBe(CaptchaProvider::TURNSTILE);
});

it('swallows any settings failure and falls back to config', function (Throwable $failure): void {
    rcpBindSettings($failure);
    config(['services.turnstile.provider' => 'recaptcha']);

    expect(CaptchaProvider::current())->toBe(CaptchaProvider::RECAPTCHA);
})->with([
    'runtime exception' => [new RuntimeException('settings unavailable')],
    'type error' => [new TypeError('driver bug')],
]);

// ──────────────────────────────────────────────────────────────────────────────
// 3. CSP — Google origins only while enabled AND recaptcha
// ──────────────────────────────────────────────────────────────────────────────

it('(f) keeps today\'s header byte-for-byte in turnstile mode', function (?string $provider): void {
    rcpIsolateOrigins();
    config(['services.turnstile.provider' => $provider]);

    config(['starter-kit.security.csp_nonce' => false]);
    expect(rcpCsp())->toBe(RCP_TODAY_CSP);

    config(['starter-kit.security.csp_nonce' => true]);
    expect(rcpNormalizedNonceCsp())->toBe(str_replace(
        "script-src 'self' 'unsafe-inline' ",
        "script-src 'self' 'nonce-X' ",
        RCP_TODAY_CSP,
    ));
})->with(['unset' => [null], 'explicit turnstile' => ['turnstile']]);

it('(f) adds the Google reCAPTCHA origins when enabled and recaptcha', function (): void {
    rcpIsolateOrigins();
    config(['services.turnstile.provider' => 'recaptcha', 'starter-kit.security.csp_nonce' => false]);

    $policy = rcpCsp();

    expect(rcpDirective($policy, 'script-src'))->toBe(
        "script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com https://www.google.com/recaptcha/ https://www.gstatic.com/recaptcha/"
    )
        ->and(rcpDirective($policy, 'frame-src'))->toBe(
            'frame-src https://challenges.cloudflare.com https://www.youtube-nocookie.com https://www.google.com/recaptcha/ https://recaptcha.google.com/recaptcha/'
        )
        ->and(rcpDirective($policy, 'connect-src'))->toBe(
            "connect-src 'self' https://challenges.cloudflare.com https://www.google.com/recaptcha/"
        );

    // Nothing else moves.
    $untouched = static fn (string $p): array => array_values(array_filter(
        explode('; ', $p),
        static fn (string $d): bool => ! preg_match('#^(script|frame|connect)-src #', $d),
    ));

    expect($untouched($policy))->toBe($untouched(RCP_TODAY_CSP));
});

it('(f) adds the Google script origins in nonce mode too, without unsafe-inline', function (): void {
    rcpIsolateOrigins();
    config(['services.turnstile.provider' => 'recaptcha', 'starter-kit.security.csp_nonce' => true]);

    $policy = rcpCsp();

    expect(rcpDirective($policy, 'script-src'))
        ->toMatch("#^script-src 'self' 'nonce-[A-Za-z0-9]{40}' https://challenges\.cloudflare\.com https://www\.google\.com/recaptcha/ https://www\.gstatic\.com/recaptcha/$#")
        ->not->toContain("'unsafe-inline'")
        ->and(rcpDirective($policy, 'frame-src'))->toContain('https://www.google.com/recaptcha/ https://recaptcha.google.com/recaptcha/');
});

it('(f) keeps today\'s header byte-for-byte when CAPTCHA is disabled, even with recaptcha selected', function (): void {
    rcpIsolateOrigins();
    rcpBindSettings('recaptcha');
    config(['services.turnstile.enabled' => false, 'services.turnstile.provider' => 'recaptcha']);

    config(['starter-kit.security.csp_nonce' => false]);
    expect(rcpCsp())->toBe(RCP_TODAY_CSP);

    config(['starter-kit.security.csp_nonce' => true]);
    expect(rcpNormalizedNonceCsp())->toBe(str_replace(
        "script-src 'self' 'unsafe-inline' ",
        "script-src 'self' 'nonce-X' ",
        RCP_TODAY_CSP,
    ));

    // The config flag short-circuits: the settings read never happens.
    expect(RecaptchaProviderProbe::$settingsReads)->toBe([]);
});

it('(f) still emits a header when the settings read blows up', function (): void {
    rcpIsolateOrigins();
    rcpBindSettings(new RuntimeException('settings unavailable'));
    config(['starter-kit.security.csp_nonce' => false]);

    expect(rcpCsp())->toBe(RCP_TODAY_CSP);
});

// ──────────────────────────────────────────────────────────────────────────────
// 4. Inertia shared prop
// ──────────────────────────────────────────────────────────────────────────────

it('shares captchaProvider as a VALUES member, never null', function (mixed $configured, string $expected): void {
    config(['services.turnstile.provider' => $configured]);

    $shared = Inertia::getShared('captchaProvider');

    expect($shared)->toBeInstanceOf(Closure::class)
        ->and($shared())->toBe($expected);
})->with([
    'unset' => [null, 'turnstile'],
    'recaptcha' => ['recaptcha', 'recaptcha'],
    'garbage' => ['hcaptcha', 'turnstile'],
]);
