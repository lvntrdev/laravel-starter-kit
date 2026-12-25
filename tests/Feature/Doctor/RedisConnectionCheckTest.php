<?php

/*
|--------------------------------------------------------------------------
| RedisConnectionCheck Testleri
|--------------------------------------------------------------------------
*/

use Lvntr\StarterKit\Console\Doctor\Checks\RedisConnectionCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorStatus;

test('cache driver redis değilse warn döner', function () {
    config()->set('cache.default', 'file');
    config()->set('session.driver', 'file');

    $check = new RedisConnectionCheck;
    $report = $check->run();

    expect($report->status)->toBe(DoctorStatus::Warn)
        ->and($report->message)->toContain('Cache or session is not using Redis')
        ->and($report->hint)->not->toBeEmpty();
});

test('cache driver redis iken bağlantı başarısızsa fail döner', function () {
    config()->set('cache.default', 'redis');
    config()->set('database.redis.default.host', '127.0.0.1');
    config()->set('database.redis.cache.host', '127.0.0.1'); // cache store'un bağlantısı
    config()->set('database.redis.cache.port', 19999); // Olmayan port

    $check = new RedisConnectionCheck;
    $report = $check->run();

    // 2 saniye TCP timeout ile fail beklenir
    expect($report->status)->toBe(DoctorStatus::Fail)
        ->and($report->hint)->not->toBeEmpty();
});

test('report name doğru', function () {
    $check = new RedisConnectionCheck;
    expect($check->name())->toBe('Redis Connection');
});

test('cache store kendi bağlantısından test edilir', function () {
    config()->set('cache.stores.redis.connection', 'cache');
    config()->set('cache.stores.redis.lock_connection', 'locks');
    config()->set('database.redis.cache.host', '127.0.0.1');
    config()->set('database.redis.cache.port', 19999);

    expect(RedisConnectionCheck::connectionsInUse(cache: true, session: true))->toBe(['cache', 'locks', 'default'])
        ->and(RedisConnectionCheck::connectionsInUse(cache: true, session: false))->toBe(['cache', 'locks'])
        ->and(fn () => RedisConnectionCheck::probe('cache'))->toThrow(RuntimeException::class, 'TCP connection to Redis failed');
});

test('REDIS_URL, tls:// ve Unix soketi doğru adrese bağlanır', function (array $config, string $expected) {
    config()->set('database.redis.probe', $config);

    expect(fn () => RedisConnectionCheck::probe('probe'))->toThrow(RuntimeException::class, $expected);
})->with([
    'url' => [['url' => 'redis://user:x@127.0.0.1:19998/0', 'host' => 'unused.invalid', 'port' => 1], 'refused'],
    'tls' => [['host' => 'tls://127.0.0.1', 'port' => 19998], 'refused'],
    'socket' => [['host' => '/nonexistent/redis.sock', 'port' => 0], 'No such file'],
]);
