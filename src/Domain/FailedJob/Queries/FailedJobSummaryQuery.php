<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob\Queries;

use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;

/**
 * Query: The counts and filter options around the failed job table.
 */
class FailedJobSummaryQuery
{
    /**
     * @return array{unavailable_reason: string|null, total: int, up_to: int, queues: list<string>}
     */
    public function get(): array
    {
        if (($reason = FailedJobs::unavailableReason()) !== null) {
            return ['unavailable_reason' => $reason, 'total' => 0, 'up_to' => 0, 'queues' => []];
        }

        // The count stops at the same id the bulk actions stop at.
        $upTo = (int) FailedJob::query()->max('id');

        return [
            'unavailable_reason' => null,
            'total' => FailedJob::query()->where('id', '<=', $upTo)->count(),
            'up_to' => $upTo,
            'queues' => array_values(FailedJob::query()->distinct()->orderBy('queue')->pluck('queue')->all()),
        ];
    }
}
