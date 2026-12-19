<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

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

            foreach ($connections as $connection) {
                self::probe($connection);
            }

            return DoctorReport::ok(
                $this->name(),
                (string) __('sk-doctor.redis_connection.connected', [
                    'host' => config("database.redis.{$connections[0]}.host", '127.0.0.1'),
                    'port' => (int) config("database.redis.{$connections[0]}.port", 6379),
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
     */
    public static function probe(string $connection = 'default'): void
    {
        // 2 saniye timeout: socket bağlantısını bloke etmemek için
        $redisHost = config("database.redis.{$connection}.host", '127.0.0.1');
        $redisPort = (int) config("database.redis.{$connection}.port", 6379);

        $socket = @stream_socket_client(
            "tcp://{$redisHost}:{$redisPort}",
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
    }
}
