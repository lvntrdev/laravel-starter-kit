<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob\Actions;

use Lvntr\StarterKit\Domain\FailedJob\FailedJobRetrier;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Put one failed job back on its queue.
 */
class RetryFailedJobAction extends BaseAction
{
    public function __construct(private readonly FailedJobRetrier $retrier) {}

    /**
     * @throws ApiException see FailedJobRetrier::retry()
     */
    public function execute(int $id): void
    {
        // Not in a transaction: a rollback could bring the row back after the job is already queued.
        $job = $this->retrier->retry($id);

        FailedJobs::audit('updated', 'Failed job retried', ['name' => $job->jobName(), 'queue' => $job->queue], $job);
    }
}
