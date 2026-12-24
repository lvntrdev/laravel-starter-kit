<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Support\PersonalDataMasker;
use Throwable;

/**
 * Puts one failed job back on its queue through the framework's `queue:retry`.
 *
 * The command pushes first and deletes the row afterwards, so a push that throws
 * keeps the row. What it does not notice is checked here: an unknown id, and a
 * connection whose push does nothing.
 */
class FailedJobRetrier
{
    private const REASON_LENGTH = 300;

    /**
     * @return FailedJob the row as it was before the retry
     *
     * @throws ApiException 404 the row is gone, 409 the lock is taken, 422 a retry would lose the job, 503 the push failed
     */
    public function retry(int $id): FailedJob
    {
        return FailedJobs::locked(function () use ($id): FailedJob {
            // Not from a replica: it may still show a job that was already retried.
            $job = FailedJob::onWriteConnection()->find($id) ?? throw ApiException::notFound((string) __('sk-failed-jobs.errors.not_found'));

            if (($refusal = FailedJobs::retryRefusal($job)) !== null) {
                throw ApiException::unprocessable($refusal);
            }

            try {
                Artisan::call('queue:retry', ['id' => [$job->frameworkId()]]);
            } catch (Throwable $e) {
                $cause = $this->cause($e);

                report($cause);

                throw new ApiException(503, (string) __('sk-failed-jobs.errors.push_failed', ['reason' => $this->reason($cause)]), $cause);
            }

            // The command exits 0 whatever happened. Compared by primary key: a job
            // that fails again at once comes back as a new row.
            if (FailedJob::onWriteConnection()->whereKey($id)->exists()) {
                throw new ApiException(503, (string) __('sk-failed-jobs.errors.not_retried'));
            }

            return $job;
        });
    }

    /**
     * The message of a QueryException repeats the SQL with its bindings, and one of
     * them is the payload: neither the answer nor the log may carry it.
     */
    private function cause(Throwable $e): Throwable
    {
        while ($e instanceof QueryException && $e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return $e;
    }

    private function reason(Throwable $e): string
    {
        // Masked before it is cut: half an email address is no longer recognised.
        $reason = PersonalDataMasker::maskText(mb_scrub($e->getMessage(), 'UTF-8'));

        return mb_substr($reason !== '' ? $reason : $e::class, 0, self::REASON_LENGTH);
    }
}
