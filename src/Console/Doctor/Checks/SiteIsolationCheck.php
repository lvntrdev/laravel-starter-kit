<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Doctor\DoctorCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;
use Throwable;

/** Inspect effective configuration, including cached config, without touching other sites' keys. */
final class SiteIsolationCheck implements DoctorCheck
{
    public function name(): string
    {
        return (string) __('sk-doctor.isolation.name');
    }

    public function run(): DoctorReport
    {
        $store = (string) config('cache.default');
        $cache = config("cache.stores.{$store}.driver", $store);
        $queue = (string) config('queue.default');
        $session = config('session.driver');
        $redisQueue = config("queue.connections.{$queue}.driver", $queue) === 'redis';
        $names = [];
        if (in_array($cache, ['redis', 'memcached', 'database', 'dynamodb'], true) || $session === 'redis') {
            $names['CACHE_PREFIX'] = config("cache.stores.{$store}.prefix") ?? config('cache.prefix');
        }
        if ($cache === 'redis' || $session === 'redis' || $redisQueue || config()->has('horizon.prefix')) {
            $names['REDIS_PREFIX'] = config('database.redis.options.prefix');
        }
        if (config()->has('horizon.prefix')) {
            $names['HORIZON_PREFIX'] = config('horizon.prefix');
        }
        if (! in_array($session, [null, 'array'], true)) {
            $names['SESSION_COOKIE'] = config('session.cookie');
        }

        $risks = [];
        $seen = [];
        foreach ($names as $key => $value) {
            $name = Str::slug((string) $value);
            if ($this->isGeneric($name)) {
                $risks[] = $key;
            }
            if (isset($seen[$name])) {
                $risks[] = $seen[$name];
                $risks[] = $key;
            }
            $seen[$name] = $key;
        }

        if (array_key_exists('REDIS_PREFIX', $names)) {
            $connections = ['default'];
            if ($redisQueue) {
                $connections[] = config("queue.connections.{$queue}.connection") ?: 'default';
            }
            if ($session === 'redis') {
                $connections[] = config('session.connection') ?: 'default';
            }
            if (config('horizon.use')) {
                $connections[] = config('horizon.use');
            }
            $cacheConnection = $cache === 'redis' ? (string) config("cache.stores.{$store}.connection", 'default') : null;

            try {
                $cacheDb = $cacheConnection === null ? null : $this->redisDatabase($cacheConnection);
                foreach (array_unique($connections) as $connection) {
                    if ($cacheConnection === $connection || ($cacheDb !== null && $cacheDb === $this->redisDatabase($connection))) {
                        $risks[] = 'REDIS_CACHE_DB';
                    }
                }

                // Per-connection options may override a safe global prefix.
                if ($cacheConnection !== null) {
                    $connections[] = $cacheConnection;
                }
                foreach (array_unique($connections) as $connection) {
                    $options = config("database.redis.{$connection}", []);
                    $override = $options['prefix'] ?? $options['options']['prefix'] ?? null;
                    if ($override !== null && $this->isGeneric(Str::slug((string) $override))) {
                        $risks[] = 'REDIS_PREFIX';
                    }
                }
            } catch (Throwable) {
                $risks[] = 'REDIS_URL';
            }
        }

        if ($risks !== []) {
            return DoctorReport::criticalWarning(
                $this->name(),
                __('sk-doctor.isolation.risk', ['keys' => implode(', ', array_unique($risks))]),
                __('sk-doctor.isolation.hint'),
            );
        }

        return DoctorReport::ok($this->name(), __('sk-doctor.isolation.ok'));
    }

    private function isGeneric(string $name): bool
    {
        $base = preg_replace('/(?:^|-)(?:database|cache|redis|horizon|session|horizon-prefix)$/', '', $name);

        return in_array($base, [
            '', 'laravel', 'lvntr-laravel-starter-kit', 'app', 'default',
            Str::slug(Str::snake('LVNTR LARAVEL STARTER KIT')),
            Str::slug((string) config('app.name')),
            Str::slug(Str::snake((string) config('app.name'))),
        ], true);
    }

    /** @return array{string, int, int}|null */
    private function redisDatabase(string $connection): ?array
    {
        $config = config("database.redis.{$connection}");
        if (! is_array($config)) {
            return null;
        }

        $options = (new ConfigurationUrlParser)->parseConfiguration($config);
        $host = strtolower((string) ($options['path'] ?? $options['host'] ?? '127.0.0.1'));
        $host = preg_replace('#^\w+://#', '', $host) ?? $host;

        return [$host === 'localhost' ? '127.0.0.1' : $host, (int) ($options['port'] ?? 6379), (int) ($options['database'] ?? 0)];
    }
}
