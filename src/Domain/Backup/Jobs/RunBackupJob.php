<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Lvntr\StarterKit\Domain\Backup\BackupArchives;
use Lvntr\StarterKit\Domain\Backup\BackupRunState;
use Throwable;

/**
 * Runs `backup:run` for one start from the panel.
 *
 * A backup usually outlives the connection's `retry_after`, so the queue hands
 * the same job to a second worker while the first still works. The state
 * decides: only the delivery that finds its own id `queued` runs, any other one
 * ends without a word. The second try exists for that delivery alone; with one
 * try the queue would file it as a failed job.
 */
final class RunBackupJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public const FAILURE_EVENT = 'Spatie\Backup\Events\BackupHasFailed';

    /** `--isolated` alone answers 0, a success, when another run holds the lock. */
    public const LOCKED_EXIT_CODE = 75;

    public int $tries = 2;

    public int $timeout;

    public bool $failOnTimeout = true;

    private static ?Throwable $failure = null;

    public function __construct(public readonly string $runId)
    {
        $this->timeout = BackupRunState::timeout();
        $this->onQueue(config('starter-kit.backups.queue'));
    }

    /**
     * Listens to FAILURE_EVENT, registered once by the service provider. The
     * command reports a failure by its exit code only; the cause is in the event.
     */
    public static function recordFailure(object $event): void
    {
        $exception = $event->exception ?? null;

        // The first one names the disk; a later one only sums up.
        if ($exception instanceof Throwable) {
            self::$failure ??= $exception;
        }
    }

    public function handle(BackupRunState $state): void
    {
        if (! $state->claim($this->runId, $this->timeout)) {
            return;
        }

        self::$failure = null;

        try {
            $exitCode = Artisan::call('backup:run', ['--isolated' => self::LOCKED_EXIT_CODE]);
        } catch (Throwable $e) {
            // Not rethrown: a second try must not start a second backup.
            report($e);
            self::$failure ??= $e;
            $exitCode = 1;
        }

        $error = self::$failure === null ? null : BackupArchives::errorText(self::$failure);
        self::$failure = null;

        match ($exitCode) {
            0 => $state->succeed($this->runId, $error),
            self::LOCKED_EXIT_CODE => $state->fail($this->runId, BackupRunState::REASON_LOCKED),
            default => $state->fail($this->runId, BackupRunState::REASON_FAILED, $error),
        };
    }

    /** Runs when the timeout killed the backup. Leaves a finished run alone. */
    public function failed(?Throwable $exception): void
    {
        app(BackupRunState::class)->fail($this->runId, BackupRunState::REASON_INTERRUPTED);
    }
}
