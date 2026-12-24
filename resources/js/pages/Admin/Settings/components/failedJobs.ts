// resources/js/pages/Admin/Settings/components/failedJobs.ts

/** Vendor route (src/routes/failed-jobs.php); a vendor page cannot rely on the app's generated routes. */
export const FAILED_JOBS_URL = '/settings/failed-jobs';

export interface FailedJob {
    id: number;
    name: string;
    connection: string;
    queue: string;
    failed_at: string;
    /** First line of the exception. */
    error: string;
    can_retry: boolean;
}

export interface FailedJobWithException extends FailedJob {
    exception: string;
}

export interface FailedJobSummary {
    /** Set when the failed jobs are not kept in a table this screen can read. */
    unavailable_reason: string | null;
    total: number;
    /** Highest id behind `total`; the bulk actions stop there. */
    up_to: number;
    queues: string[];
}

export interface RetryAllResult {
    retried: number;
    /** Can never be retried. */
    skipped: number;
    /** Can be retried, but were not reached this time. */
    remaining: number;
    /** Why the run ended early, translated. */
    stopped_by: string | null;
}
