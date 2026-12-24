<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Maintenance;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Whether the site is down, and the secret that lets a browser through.
 */
final readonly class MaintenanceState
{
    public const LOCK_KEY = 'sk:maintenance';

    private const LOCK_TTL_SECONDS = 60;

    private const LOCK_WAIT_SECONDS = 5;

    private function __construct(
        public bool $active,
        public ?string $secret,
    ) {}

    /**
     * Keeps two administrators from closing or opening the site at the same time.
     * Same posture as the kit's other locks: a cache store without locks runs unprotected.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws ApiException 409 when the lock stays taken
     */
    public static function locked(Closure $callback): mixed
    {
        // Servers that share the maintenance state must share the lock too.
        $name = config('app.maintenance.driver') === 'cache' ? config('app.maintenance.store') : null;
        $store = Cache::store($name ?: null)->getStore();

        if (! $store instanceof LockProvider) {
            return $callback();
        }

        $lock = $store->lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw ApiException::conflict((string) __('sk-maintenance.errors.busy'));
        }

        try {
            return $callback();
        } finally {
            // The site is down by now: an error here would cost the administrator the cookie.
            rescue(fn () => $lock->release());
        }
    }

    public static function current(): self
    {
        $maintenance = app()->maintenanceMode();
        $active = $maintenance->active();
        $secret = $active ? ($maintenance->data()['secret'] ?? null) : null;

        // Null when `php artisan down` ran without a secret.
        return new self($active, is_string($secret) && $secret !== '' ? $secret : null);
    }

    /** @return array{active: bool, bypass_url: string|null, single_server: bool} */
    public function toArray(): array
    {
        return [
            'active' => $this->active,
            'bypass_url' => $this->secret === null ? null : url($this->secret),
            // The file driver closes only the server that holds the file.
            'single_server' => config('app.maintenance.driver', 'file') === 'file',
        ];
    }
}
