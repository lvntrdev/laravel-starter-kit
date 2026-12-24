<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup;

use BadMethodCallException;
use Closure;
use Error;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * The last backup started from the panel, kept in the cache.
 *
 * Every change is made under one lock and, except for a new start, only by the
 * job whose id the state holds. A run past `expires_at` reads as failed, so a
 * dead worker cannot block the next backup for good.
 *
 * @phpstan-type Run array{id: string, status: string, requested_by: int|string|null, requested_at: string, finished_at: string|null, expires_at: int, reason: string|null, error: string|null}
 */
class BackupRunState
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const ACTIVE = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    // Keys under `sk-backups.run_errors`: translated when shown, because the
    // worker does not know the language of the admin.
    public const REASON_FAILED = 'failed';

    public const REASON_LOCKED = 'locked';

    public const REASON_INTERRUPTED = 'interrupted';

    private const KEY = 'starter-kit:backup-run';

    private const LOCK_KEY = 'starter-kit:backup-run:lock';

    private const LOCK_TTL_SECONDS = 10;

    /** Longer than the TTL, so a lock left by a dead process is outwaited. */
    private const LOCK_WAIT_SECONDS = 12;

    /** Seconds a backup may take. */
    public static function timeout(): int
    {
        // Zero would mean no limit at all.
        return max(1, (int) config('starter-kit.backups.timeout', 3600) ?: 3600);
    }

    /**
     * @return Run
     *
     * @throws ApiException 409 while another run is active, 503 when the cache does not keep the run
     */
    public function start(int|string|null $userId): array
    {
        return $this->locked(function () use ($userId): array {
            if ($this->isActive()) {
                throw ApiException::conflict((string) __('sk-backups.blocked.active'));
            }

            return $this->write([
                'id' => (string) Str::uuid(),
                'status' => self::STATUS_QUEUED,
                'requested_by' => $userId,
                'requested_at' => now()->toIso8601String(),
                'finished_at' => null,
                'expires_at' => now()->getTimestamp() + self::timeout(),
                'reason' => null,
                'error' => null,
            ]);
        });
    }

    /** Takes a queued run. False for a redelivery and for a run that expired or was replaced. */
    public function claim(string $id, int $timeout): bool
    {
        return $this->locked(function () use ($id, $timeout): bool {
            $run = $this->current();

            if ($run === null || $run['id'] !== $id || $run['status'] !== self::STATUS_QUEUED) {
                return false;
            }

            $this->write([...$run, 'status' => self::STATUS_RUNNING, 'expires_at' => now()->getTimestamp() + $timeout]);

            return true;
        });
    }

    /** `$error` on a succeeded run is a destination that did not get its copy. */
    public function succeed(string $id, ?string $error = null): void
    {
        $this->finish($id, self::STATUS_SUCCEEDED, null, $error);
    }

    /** @param  self::REASON_*  $reason  shown when there is no error text */
    public function fail(string $id, string $reason, ?string $error = null): void
    {
        $this->finish($id, self::STATUS_FAILED, $reason, $error);
    }

    /** Takes back a start whose job never reached the queue. */
    public function forget(string $id): void
    {
        $this->locked(function () use ($id): void {
            if (($this->read()['id'] ?? null) === $id) {
                Cache::forget(self::KEY);
            }
        });
    }

    public function isActive(): bool
    {
        return in_array($this->current()['status'] ?? null, self::ACTIVE, true);
    }

    /** When the active run was started; an archive newer than that may still be written. */
    public function activeSince(): ?int
    {
        $run = $this->current();

        return $run !== null && $this->unfinished($run) ? Carbon::parse($run['requested_at'])->getTimestamp() : null;
    }

    /** @return array{status: string, requested_at: string, finished_at: string|null, error: string|null}|null */
    public function forPanel(): ?array
    {
        $run = $this->current();

        return $run === null ? null : [
            'status' => $run['status'],
            'requested_at' => $run['requested_at'],
            'finished_at' => $run['finished_at'],
            'error' => $run['error'] ?? ($run['reason'] === null ? null : (string) __("sk-backups.run_errors.{$run['reason']}")),
        ];
    }

    /**
     * The run as it counts now: an active one past its time has failed.
     *
     * @return Run|null
     */
    private function current(): ?array
    {
        $run = $this->read();

        if ($run === null || ! $this->unfinished($run) || now()->getTimestamp() <= $run['expires_at']) {
            return $run;
        }

        return [
            ...$run,
            'status' => self::STATUS_FAILED,
            'finished_at' => now()->setTimestamp($run['expires_at'])->toIso8601String(),
            'reason' => self::REASON_INTERRUPTED,
        ];
    }

    /** Reads the stored status, not the expired one: a late result is still the true one. */
    private function finish(string $id, string $status, ?string $reason, ?string $error): void
    {
        $this->locked(function () use ($id, $status, $reason, $error): void {
            $run = $this->read();

            if ($run === null || $run['id'] !== $id || ! $this->unfinished($run)) {
                return;
            }

            $this->write([...$run, 'status' => $status, 'finished_at' => now()->toIso8601String(), 'reason' => $reason, 'error' => $error]);
        });
    }

    /** @param  Run  $run */
    private function unfinished(array $run): bool
    {
        return in_array($run['status'], self::ACTIVE, true);
    }

    /** @return Run|null */
    private function read(): ?array
    {
        $run = Cache::get(self::KEY);

        return is_array($run) ? $run : null;
    }

    /**
     * @param  Run  $run
     * @return Run
     *
     * @throws ApiException 503 when the cache keeps nothing: the job would find no run and end without a backup
     */
    private function write(array $run): array
    {
        if (! Cache::forever(self::KEY, $run)) {
            throw new ApiException(503, (string) __('sk-backups.errors.state_not_saved'));
        }

        return $run;
    }

    /**
     * Same posture as the kit's other locks: a cache store without locks runs unprotected.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws ApiException 409 when the lock stays taken
     */
    private function locked(Closure $callback): mixed
    {
        try {
            $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);
        } catch (Error|BadMethodCallException) {
            return $callback();
        }

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw ApiException::conflict((string) __('sk-backups.errors.busy'));
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
