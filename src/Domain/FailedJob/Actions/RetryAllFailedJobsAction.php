<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob\Actions;

use Illuminate\Database\Eloquent\Builder;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobRetrier;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Put the failed jobs the admin saw back on their queues, oldest first.
 */
class RetryAllFailedJobsAction extends BaseAction
{
    public const LIMIT = 500;

    private const CHUNK = 100;

    public function __construct(private readonly FailedJobRetrier $retrier) {}

    /**
     * `skipped` rows can never be retried and stay. `remaining` rows can be, but
     * were not reached: the limit or `stopped_by`, the first push that failed.
     *
     * @param  int  $upTo  highest id the admin saw; later failures are left alone
     * @return array{retried: int, skipped: int, remaining: int, stopped_by: string|null}
     */
    public function execute(int $upTo): array
    {
        $connections = FailedJob::query()->where('id', '<=', $upTo)->distinct()->pluck('connection')
            ->filter(static fn (mixed $connection): bool => FailedJobs::keepsPushedJobs((string) $connection))
            ->values()
            ->all();

        // Left out in SQL, so old rows that cannot be retried do not use up the limit.
        $retryable = static fn (): Builder => FailedJob::onWriteConnection()->where('id', '<=', $upTo)->whereIn('connection', $connections);

        $skipped = FailedJob::query()->where('id', '<=', $upTo)->whereNotIn('connection', $connections)->count();
        $retried = 0;
        $refused = 0;
        $stoppedBy = null;

        try {
            foreach ($retryable()->select('id')->lazyById(self::CHUNK) as $row) {
                if ($retried === self::LIMIT) {
                    break;
                }

                try {
                    $this->retrier->retry($row->id);
                    $retried++;
                } catch (ApiException $e) {
                    if ($e->getStatusCode() === 404) {
                        continue;
                    }

                    if ($e->getStatusCode() === 422) {
                        $refused++;

                        continue;
                    }

                    $stoppedBy = $e->getMessage();

                    break;
                }
            }
        } finally {
            // Also when the run breaks off: the earlier jobs are already queued.
            if ($retried > 0) {
                FailedJobs::audit('updated', 'Failed jobs retried', ['retried' => $retried, 'skipped' => $skipped + $refused]);
            }
        }

        return [
            'retried' => $retried,
            'skipped' => $skipped + $refused,
            'remaining' => max(0, $retryable()->count() - $refused),
            'stopped_by' => $stoppedBy,
        ];
    }
}
