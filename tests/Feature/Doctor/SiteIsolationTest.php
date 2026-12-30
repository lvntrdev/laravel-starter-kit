<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Vite;
use Lvntr\StarterKit\Console\Doctor\Checks\InertiaSsrCheck;
use Lvntr\StarterKit\Console\Doctor\Checks\SiteIsolationCheck;
use Lvntr\StarterKit\StarterKitServiceProvider;

beforeEach(function (): void {
    config([
        'cache.default' => 'redis', 'cache.stores.redis.connection' => 'cache', 'cache.prefix' => 'alpha_cache_',
        'queue.default' => 'redis', 'session.driver' => 'redis', 'session.cookie' => 'alpha_session',
        'database.redis.options.prefix' => 'alpha_redis_', 'horizon.prefix' => 'alpha_horizon:',
        'database.redis.default' => ['host' => '127.0.0.1', 'database' => 0],
        'database.redis.cache' => ['host' => 'localhost', 'database' => 1],
        'inertia.ssr.enabled' => true, 'inertia.ssr.url' => 'http://127.0.0.1:23000',
        'inertia.ssr.ensure_bundle_exists' => false,
    ]);
    Http::preventStrayRequests();
});

it('registers both checks for the system health report without probing disabled SSR', function (): void {
    Http::fake();
    config(['inertia.ssr.enabled' => false]);
    $exit = Artisan::call('sk:doctor', ['--json' => true, '--only' => 'inertia-ssr,site-isolation']);
    expect($exit)->toBe(0)->and(json_decode(Artisan::output(), true)['summary']['ok'])->toBe(2);
    Http::assertNothingSent();
});

it('detects common and duplicated namespaces without leaking configured names', function (): void {
    config(['cache.prefix' => 'laravel-cache-', 'session.cookie' => 'lvntr_laravel_starter_kit_session',
        'database.redis.options.prefix' => 'private-tenant', 'horizon.prefix' => 'private-tenant']);
    $report = (new SiteIsolationCheck)->run();
    expect($report->isWarn())->toBeTrue()->and($report->critical)->toBeTrue()
        ->and($report->message)->toContain('CACHE_PREFIX', 'REDIS_PREFIX', 'HORIZON_PREFIX', 'SESSION_COOKIE')
        ->not->toContain('private-tenant');
});

it('checks the resolved Redis URL and catches a cache sharing its database with a queue', function (): void {
    config(['queue.connections.redis.connection' => 'jobs',
        'database.redis.jobs' => ['url' => 'redis://:private@127.0.0.1:6379/1', 'database' => 3]]);
    $report = (new SiteIsolationCheck)->run();
    expect($report->isWarn())->toBeTrue()->and($report->critical)->toBeTrue()->and($report->message)->toContain('REDIS_CACHE_DB')->not->toContain('private');
    config(['database.redis.jobs.url' => 'redis://127.0.0.1:6380/1']);
    expect((new SiteIsolationCheck)->run()->isOk())->toBeTrue();
});

it('does not mark a different service on the same port as healthy SSR', function (): void {
    Http::fake(['127.0.0.1:23000/health' => Http::response(['status' => 'OK'])]);
    $report = (new InertiaSsrCheck)->run();
    expect($report->isFail())->toBeTrue()->and($report->message)->toContain('23000');
    Http::assertSentCount(1);
});

it('checks the configured SSR endpoint and flags the shared default port', function (int $port, string $status): void {
    config(['inertia.ssr.url' => 'http://127.0.0.1:'.$port]);
    Http::fake(['*' => Http::response(['status' => 'OK', 'timestamp' => 123])]);
    expect((new InertiaSsrCheck)->run()->status->value)->toBe($status);
    Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === "http://127.0.0.1:{$port}/health");
})->with([[23000, 'ok'], [13714, 'warn']]);

it('rejects a stale bundle port before making an HTTP call', function (): void {
    $dir = sys_get_temp_dir().'/ssr-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    try {
        touch($dir.'/app.js');
        file_put_contents($dir.'/sk-ssr-port.txt', '24000');
        config(['inertia.ssr.bundle' => $dir.'/app.js']);
        Http::fake();
        $report = (new InertiaSsrCheck)->run();
        expect($report->isFail())->toBeTrue()->and($report->message)->toContain('23000');
        Http::assertNothingSent();
    } finally {
        unlink($dir.'/app.js');
        unlink($dir.'/sk-ssr-port.txt');
        rmdir($dir);
    }
});

it('uses the Vite hot server without checking the production port', function (): void {
    Http::fake();
    Vite::shouldReceive('isRunningHot')->once()->andReturnTrue();
    expect((new InertiaSsrCheck)->run()->message)->toContain('Vite');
    Http::assertNothingSent();
});

it('maps the port to the Laravel client and fails closed on a malformed value', function (): void {
    $provider = app()->getProvider(StarterKitServiceProvider::class);
    $apply = new ReflectionMethod($provider, 'applyVendorConfigDefaults');
    $saved = $_ENV;
    try {
        $_ENV['INERTIA_SSR_ENABLED'] = 'true';
        $_ENV['INERTIA_SSR_PORT'] = '23123';
        config(['starter-kit' => require dirname(__DIR__, 3).'/config/starter-kit.php']);
        $apply->invoke($provider);
        expect(config('inertia.ssr.url'))->toBe('http://127.0.0.1:23123');
        $_ENV['INERTIA_SSR_URL'] = 'http://127.0.0.1:25252';
        config(['starter-kit' => require dirname(__DIR__, 3).'/config/starter-kit.php']);
        config(['inertia.ssr.url' => $_ENV['INERTIA_SSR_URL']]);
        $apply->invoke($provider);
        expect(config('inertia.ssr.url'))->toBe('http://127.0.0.1:25252');
        unset($_ENV['INERTIA_SSR_URL']);
        $_ENV['INERTIA_SSR_PORT'] = '70000';
        config(['starter-kit' => require dirname(__DIR__, 3).'/config/starter-kit.php']);
        $apply->invoke($provider);
        expect(config('inertia.ssr.enabled'))->toBeFalse()->and((new InertiaSsrCheck)->run()->isFail())->toBeTrue();
    } finally {
        $_ENV = $saved;
    }
});

it('detects app-name defaults and unsafe per-connection overrides', function (): void {
    config(['app.name' => 'Site One', 'session.cookie' => 'site_one_session', 'database.redis.cache.prefix' => '']);
    expect((new SiteIsolationCheck)->run()->message)->toContain('SESSION_COOKIE', 'REDIS_PREFIX');
});

it('reports unreachable renderers without exposing credentials or the endpoint', function (): void {
    config(['inertia.ssr.url' => 'https://demo:private@renderer.invalid:24001']);
    Http::fake(['*' => Http::failedConnection()]);
    $report = (new InertiaSsrCheck)->run();
    expect($report->isFail())->toBeTrue()->and($report->message)->toContain('24001')->not->toContain('private', 'renderer.invalid');
});
