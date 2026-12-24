<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Queue\Concerns\ResolvesQueueRoutes;
use Lvntr\StarterKit\Domain\Backup\BackupArchives;
use Lvntr\StarterKit\Domain\Backup\BackupRunState;
use Lvntr\StarterKit\Domain\Backup\Jobs\RunBackupJob;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;
use Throwable;

/**
 * Action: Queue a backup. One at a time: two would share a temporary folder.
 */
class StartBackupAction extends BaseAction
{
    use ResolvesQueueRoutes;

    public function __construct(
        private readonly BackupArchives $archives,
        private readonly BackupRunState $state,
    ) {}

    /** Why this app cannot take a backup from the panel, translated; null when it can. */
    public function refusal(): ?string
    {
        if (! $this->archives->installed()) {
            return (string) __('sk-backups.blocked.not_installed');
        }

        // Asked the same way the bus does: the app may route this job elsewhere.
        $connection = (string) ($this->resolveConnectionFromQueueRoute(new RunBackupJob('')) ?? config('queue.default'));

        // A backup takes minutes and would be cut off inside a web request.
        return FailedJobs::keepsPushedJobs($connection)
            ? null
            : (string) __('sk-backups.blocked.queue', ['connection' => $connection]);
    }

    /**
     * @throws ApiException 409 a backup is active, 422 see refusal(), 503 the queue did not take the job
     */
    public function execute(int|string|null $userId): void
    {
        if (($refusal = $this->refusal()) !== null) {
            throw ApiException::unprocessable($refusal);
        }

        $run = $this->state->start($userId);

        try {
            // Together, so a push that throws leaves no audit row.
            DB::transaction(function () use ($run): void {
                activity('audit')->event('created')
                    ->withProperties(['disks' => $this->archives->disks()])
                    ->log('Backup started');

                dispatch(new RunBackupJob($run['id']));
            });
        } catch (Throwable $e) {
            $this->state->forget($run['id']);
            report($e);

            throw new ApiException(503, (string) __('sk-backups.errors.not_queued'), $e);
        }
    }
}
