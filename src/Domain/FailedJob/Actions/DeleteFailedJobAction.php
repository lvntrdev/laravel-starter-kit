<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob\Actions;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Delete one failed job. It cannot be retried afterwards.
 */
class DeleteFailedJobAction extends BaseAction
{
    /**
     * @throws ApiException 404 the row is gone, 409 a retry is running
     */
    public function execute(int $id): void
    {
        FailedJobs::locked(function () use ($id): void {
            $job = FailedJob::onWriteConnection()->find($id) ?? throw ApiException::notFound((string) __('sk-failed-jobs.errors.not_found'));

            // Audit first: the table may be on another connection, where this
            // transaction could not bring the row back.
            DB::transaction(function () use ($job): void {
                FailedJobs::audit('deleted', 'Failed job deleted', ['name' => $job->jobName(), 'queue' => $job->queue], $job);

                $job->delete();
            });
        });
    }
}
