<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Redis;
use Lvntr\StarterKit\Console\Doctor\DoctorCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;
use Throwable;

/**
 * Redis bağlantısını test eder.
 * Cache driver redis değilse ya da REDIS_HOST tanımlı değilse uyarı döner.
 * Timeout: 2 saniye (plan gerekliliği).
 */
class RedisConnectionCheck implements DoctorCheck
{
    public function name(): string
    {
        return (string) __('sk-doctor.redis_connection.name');
    }

    public function run(): DoctorReport
    {
        $cacheDriver = config('cache.default', 'file');
        $sessionDriver = config('session.driver', 'file');

        // Redis kullanılmıyorsa skip
        if ($cacheDriver !== 'redis' && $sessionDriver !== 'redis') {
            return DoctorReport::warn(
                $this->name(),
                (string) __('sk-doctor.redis_connection.not_used', ['cache' => $cacheDriver, 'session' => $sessionDriver]),
                (string) __('sk-doctor.redis_connection.not_used_hint')
            );
        }

        try {
            $connections = self::connectionsInUse($cacheDriver === 'redis', $sessionDriver === 'redis');

            $endpoints = array_map(self::probe(...), $connections);

            return DoctorReport::ok(
                $this->name(),
                (string) __('sk-doctor.redis_connection.connected', [
                    'host' => $endpoints[0]['host'],
                    'port' => $endpoints[0]['port'],
                ])
            );
        } catch (Throwable $e) {
            return DoctorReport::fail(
                $this->name(),
                (string) __('sk-doctor.redis_connection.connection_failed', ['error' => $e->getMessage()]),
                (string) __('sk-doctor.redis_connection.connection_failed_hint')
            );
        }
    }

    /**
     * The cache store talks to its own connection (`cache`, database 1), not to
     * `default`; a server that answers on one can refuse the other. Its atomic
     * locks use a third setting, which Laravel ships as `default`.
     *
     * @return list<string>
     */
    public static function connectionsInUse(bool $cache, bool $session): array
    {
        $store = (string) (config('cache.stores.redis.connection') ?? 'default');

        return array_values(array_unique(array_filter([
            $cache ? $store : null,
            $cache ? (string) (config('cache.stores.redis.lock_connection') ?? $store) : null,
            $session ? (string) (config('session.connection') ?? 'default') : null,
        ])));
    }

    /**
     * Throws when this Redis connection does not answer. Also used by
     * sk:install to decide whether a new app can default to the redis cache.
     *
     * @return array{host: string, port: int} what it connected to, without credentials
     */
    public static function probe(string $connection = 'default'): array
    {
        // 2 saniye timeout: socket bağlantısını bloke etmemek için
        // `url` wins over host and port, as in Laravel; the host may name a scheme
        // (tls://) or a Unix socket path.
        $config = (new ConfigurationUrlParser)->parseConfiguration((array) config("database.redis.{$connection}", []));
        $redisHost = (string) preg_replace('#^\w+://#', '', (string) ($config['host'] ?? '127.0.0.1'));
        $redisHost = (string) ($config['path'] ?? $redisHost);
        $redisPort = (int) ($config['port'] ?? 6379);

        $socket = @stream_socket_client(
            str_starts_with($redisHost, '/') ? "unix://{$redisHost}" : "tcp://{$redisHost}:{$redisPort}",
            $errno,
            $errstr,
            2.0
        );

        if ($socket === false) {
            throw new \RuntimeException("TCP connection to Redis failed: {$errstr} ({$errno})");
        }

        fclose($socket);

        // Gerçek Redis ping
        Redis::connection($connection)->ping();

        return ['host' => $redisHost, 'port' => $redisPort];
    }
}
