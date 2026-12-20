<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;
use Throwable;

/**
 * Processes one chunk of a storage migration run and queues the next one
 * until the run is finished. Carries only the run id; all progress lives on
 * the run row, so a re-dispatched job resumes from its cursor.
 *
 * Unique per run: a second dispatch for a run whose job is queued or
 * running (double-clicked start, a resumed begin()) is dropped.
 */
final class RunStorageMigrationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Upper bound; WORK_SECONDS ends a slower chunk earlier. */
    public const CHUNK = 200;

    /** One attempt: a crashed chunk fails the run instead of replaying it. */
    public int $tries = 1;

    public int $timeout = 300;

    /** Below $timeout, so rclone is stopped before the worker is killed. */
    private const WORK_SECONDS = 240;

    /** Bounds the unique lock if a payload is lost without finishing or failing. */
    public int $uniqueFor = 360;

    public function __construct(public readonly int $runId) {}

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    public function handle(StorageMigrationRunner $runner): void
    {
        $run = StorageMigrationRun::query()->find($this->runId);

        if ($run === null || $runner->runChunk($run, self::CHUNK, self::WORK_SECONDS)) {
            return;
        }

        // The framework releases this job's unique lock only after handle()
        // returns; dispatching while it is still held would silently drop the
        // next chunk. The release is owner-scoped, so the framework's own
        // release afterwards cannot free the successor's lock.
        if (filled($this->uniqueLockOwner)) {
            (new UniqueLock(app(Cache::class)))->release($this);
        }

        self::dispatch($this->runId);
    }

    /**
     * Marks the run failed — only while it is still active, so a late
     * failure (timeout, retry_after redelivery) never overwrites a finished
     * run.
     */
    public function failed(?Throwable $exception): void
    {
        StorageMigrationRun::query()
            ->whereKey($this->runId)
            ->active()
            ->update([
                'status' => StorageMigrationRun::STATUS_FAILED,
                'error' => $exception?->getMessage() ?? 'The storage migration job failed.',
                'finished_at' => now(),
            ]);
    }
}
