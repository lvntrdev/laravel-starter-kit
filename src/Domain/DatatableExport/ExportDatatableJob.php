<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\DatatableExport;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Facades\DatatableExports;
use Lvntr\StarterKit\Http\Middleware\EnsureUserIsActive;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Writes a table's CSV export in the background and notifies the user who
 * asked for it.
 *
 * The payload is scalar: the user, their status and their permission are read
 * again when the job runs, so access lost in the meantime stops the export.
 */
final class ExportDatatableJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One attempt: a redelivered job must not write a second file. */
    public int $tries = 1;

    public int $timeout = 600;

    /** Bounds the unique lock if a payload is lost without finishing or failing. */
    public int $uniqueFor = 660;

    /** Seconds a running export may go without writing a chunk. */
    private const HEARTBEAT_TTL = 120;

    /** Storing the finished file reports no progress, so it gets the whole timeout. */
    private const STORE_HEARTBEAT_TTL = 600;

    /**
     * @param  array<string, mixed>  $params  the table's `filter`, `sort` and `columns`; a key the request did not carry must be absent, not null
     */
    public function __construct(
        public readonly string $key,
        public readonly int|string $userId,
        public readonly string $uuid,
        public readonly string $locale,
        public readonly array $params,
    ) {}

    public function uniqueId(): string
    {
        return $this->userId.'|'.$this->key.'|'.$this->locale.'|'.hash('sha256', serialize($this->params));
    }

    /** Present in the cache while a worker is writing this export. */
    public static function heartbeatKey(string $uuid): string
    {
        return "starter-kit:datatable-export:{$uuid}";
    }

    public function handle(DatatableExportStore $store): void
    {
        // Fallback for an app without the scheduled purge. At most hourly: it reads
        // the date of every stored file, a request each on a remote disk.
        if (Cache::add('starter-kit:datatable-export:purge', true, 3600)) {
            $store->purgeExpired();
        }

        $user = $this->user();

        if ($user === null || $this->isDenied($user)) {
            return;
        }

        // Thrown, not skipped: this worker runs other code than the web server
        // that accepted the export, and the user is waiting for an answer.
        $export = DatatableExports::get($this->key)
            ?? throw new RuntimeException("Datatable export [{$this->key}] is not registered.");

        // A worker keeps the role permissions it loaded for an earlier job, so a
        // permission revoked since then would still pass.
        if (app()->resolved(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->clearPermissionsCollection();
        }

        if (Gate::forUser($user)->denies($export['permission'])) {
            return;
        }

        try {
            $this->actingAs($user, fn () => $this->export($user, $export['source'], $store));
        } finally {
            Cache::forget(self::heartbeatKey($this->uuid));
        }
    }

    /**
     * With `retry_after` below the run time the queue delivers the job again
     * while the first worker is still writing. That second delivery fails on
     * `$tries`, but the export itself has not failed: say nothing.
     */
    public function failed(?Throwable $exception): void
    {
        $redelivered = $exception instanceof MaxAttemptsExceededException
            && ! $exception instanceof TimeoutExceededException;

        if ($redelivered && Cache::has(self::heartbeatKey($this->uuid))) {
            return;
        }

        $user = $this->user();

        if ($user !== null) {
            $this->notify($user, DatatableExportNotification::failed());
        }
    }

    private function export(Authenticatable $user, Closure $source, DatatableExportStore $store): void
    {
        $stream = tmpfile();

        if ($stream === false) {
            throw new RuntimeException('Could not create a temporary file.');
        }

        try {
            $this->beat(self::HEARTBEAT_TTL);
            $rows = $source($user)->exportTo($stream, $this->key, fn () => $this->beat(self::HEARTBEAT_TTL));

            $this->beat(self::STORE_HEARTBEAT_TTL);
            $store->put($user, $this->key, $this->uuid, $stream);
        } finally {
            // Remote adapters may already have closed the handle they got.
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->notify($user, DatatableExportNotification::ready($this->key, $this->uuid, $rows));
    }

    /**
     * Run the callback as the user, on a request that carries only the table's
     * parameters: the query builder reads both from the application.
     *
     * Everything is put back even when the callback throws. A worker would
     * otherwise carry this user into its next job, and on the `sync` driver the
     * job runs inside somebody's live request.
     */
    private function actingAs(Authenticatable $user, Closure $callback): void
    {
        /** @var Request $previousRequest */
        $previousRequest = app('request');
        // hasUser() first: user() alone would try to sign in from the session.
        $previousUser = Auth::hasUser() ? Auth::user() : null;
        $previousLocale = app()->getLocale();

        try {
            // Same root and script name, so URLs in the file keep the app's base path.
            $this->swapRequest(Request::create(
                $previousRequest->root(),
                'GET',
                $this->params,
                server: Arr::only($previousRequest->server->all(), ['SCRIPT_NAME', 'SCRIPT_FILENAME']),
            ));
            Auth::setUser($user);
            app()->setLocale($this->locale);

            $callback();
        } finally {
            $previousUser === null ? Auth::forgetUser() : Auth::setUser($previousUser);
            $this->swapRequest($previousRequest);
            app()->setLocale($previousLocale);
        }
    }

    private function swapRequest(Request $request): void
    {
        app()->instance('request', $request);
        Facade::clearResolvedInstance('request');
    }

    /** From the provider of the default guard, the one the panel signs in with. */
    private function user(): ?Authenticatable
    {
        return Auth::createUserProvider(config('auth.guards.'.Auth::getDefaultDriver().'.provider'))
            ?->retrieveById($this->userId);
    }

    private function isDenied(Authenticatable $user): bool
    {
        return EnsureUserIsActive::enforcementEnabled() && in_array(
            EnsureUserIsActive::normalizeStatus(data_get($user, EnsureUserIsActive::STATUS_ATTRIBUTE)),
            EnsureUserIsActive::deniedStatuses(),
            true,
        );
    }

    private function beat(int $ttl): void
    {
        Cache::put(self::heartbeatKey($this->uuid), true, $ttl);
    }

    /**
     * One channel at a time: a broadcaster outage is only reported. Failing the
     * job for it would send "failed" after "ready" is already in the bell.
     */
    private function notify(Authenticatable $user, DatatableExportNotification $notification): void
    {
        // Shared by both channels, as in a single send.
        $notification->id = (string) Str::uuid();
        $notification->locale($this->locale);

        foreach ($notification->via($user) as $channel) {
            try {
                Notification::sendNow($user, $notification, [$channel]);
            } catch (Throwable $e) {
                if ($channel !== 'broadcast') {
                    throw $e;
                }

                report($e);
            }
        }
    }
}
