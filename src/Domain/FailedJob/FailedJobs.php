<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob;

use BadMethodCallException;
use Closure;
use Error;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * The rules shared by everything that touches the failed job table.
 */
final class FailedJobs
{
    private const DATABASE_DRIVERS = ['database-uuids', 'database'];

    /** Their pushRaw() does nothing, and `queue:retry` deletes the row afterwards. */
    private const DRIVERS_THAT_DROP = ['sync', 'deferred', 'background', 'null'];

    private const LOCK_KEY = 'starter-kit:failed-jobs';

    /** Covers one push or one chunk of deletes, not a whole run. */
    private const LOCK_TTL_SECONDS = 60;

    private const LOCK_WAIT_SECONDS = 10;

    /**
     * Whether failed jobs go to a database table. Says nothing about where jobs
     * are queued: a Redis queue writes its failed jobs to this table too.
     */
    public static function storedInDatabase(): bool
    {
        return in_array(config('queue.failed.driver'), self::DATABASE_DRIVERS, true);
    }

    /** Why the failed jobs cannot be shown, translated; null when they can. */
    public static function unavailableReason(): ?string
    {
        if (! self::storedInDatabase()) {
            return (string) __('sk-failed-jobs.unavailable.driver', [
                'driver' => (string) (config('queue.failed.driver') ?? 'null'),
            ]);
        }

        $model = new FailedJob;

        return Schema::connection($model->getConnectionName())->hasTable($model->getTable())
            ? null
            : (string) __('sk-failed-jobs.unavailable.table', ['table' => $model->getTable()]);
    }

    /** Why a retry would lose this job, translated; null when it can be retried. */
    public static function retryRefusal(FailedJob $job): ?string
    {
        if (! self::keepsPushedJobs($job->queueConnection())) {
            return (string) __('sk-failed-jobs.errors.connection_not_retryable', ['connection' => $job->queueConnection()]);
        }

        if (! $job->hasReadablePayload()) {
            return (string) __('sk-failed-jobs.errors.payload_unreadable');
        }

        // Redis counts the attempts in the payload. Without the counter its worker
        // takes the job off the queue and then fails on it.
        return in_array('redis', self::drivers($job->queueConnection()), true) && ! $job->payloadCountsAttempts()
            ? (string) __('sk-failed-jobs.errors.payload_other_driver', ['connection' => $job->queueConnection()])
            : null;
    }

    /** Whether a job pushed to this queue connection really waits there. */
    public static function keepsPushedJobs(string $connection): bool
    {
        return array_intersect(self::drivers($connection), self::DRIVERS_THAT_DROP) === [];
    }

    /**
     * The drivers a push to this connection can end up on: failover tries its
     * members in turn. A connection that is not configured counts as `null`.
     *
     * @param  list<string>  $seen
     * @return non-empty-list<string>
     */
    private static function drivers(string $connection, array $seen = []): array
    {
        // Laravel answers the name "null" with its null driver, whatever the config says.
        $config = $connection === 'null' ? null : config("queue.connections.{$connection}");
        $driver = is_array($config) ? ($config['driver'] ?? null) : null;

        if (! is_string($driver) || in_array($connection, $seen, true)) {
            return ['null'];
        }

        if ($driver !== 'failover') {
            return [$driver];
        }

        $drivers = [];

        foreach ((array) ($config['connections'] ?? []) as $member) {
            array_push($drivers, ...(is_string($member) ? self::drivers($member, [...$seen, $connection]) : ['null']));
        }

        return $drivers === [] ? ['null'] : $drivers;
    }

    /**
     * Keeps two retries, or a retry and a delete, from working on the same row.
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
        try {
            $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);
        } catch (Error|BadMethodCallException) {
            return $callback();
        }

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw ApiException::conflict((string) __('sk-failed-jobs.errors.busy'));
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Never pass the payload or the exception: the audit log has more readers
     * than this screen.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function audit(string $event, string $description, array $properties, ?FailedJob $job = null): void
    {
        $logger = activity('audit')->event($event)->withProperties($properties);

        if ($job !== null) {
            $logger->performedOn($job);
        }

        $logger->log($description);
    }
}
