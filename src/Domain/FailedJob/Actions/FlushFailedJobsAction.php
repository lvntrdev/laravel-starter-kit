<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob\Actions;

use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Delete the failed jobs the admin saw.
 */
class FlushFailedJobsAction extends BaseAction
{
    private const CHUNK = 1000;

    /**
     * @param  int  $upTo  highest id the admin saw; later failures are left alone
     * @return int how many rows were deleted
     *
     * @throws ApiException 409 a retry is running
     */
    public function execute(int $upTo): int
    {
        $total = 0;

        try {
            do {
                $deleted = FailedJobs::locked(
                    static fn (): int => (int) FailedJob::query()->where('id', '<=', $upTo)->limit(self::CHUNK)->delete(),
                );

                $total += $deleted;
            } while ($deleted === self::CHUNK);
        } finally {
            // Also when a later chunk fails: the earlier ones are gone.
            if ($total > 0) {
                FailedJobs::audit('deleted', 'Failed jobs deleted', ['deleted' => $total]);
            }
        }

        return $total;
    }
}
