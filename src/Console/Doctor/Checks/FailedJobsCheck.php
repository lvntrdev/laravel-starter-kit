<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Console\Doctor\DoctorCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Throwable;

/**
 * Warns when a queued job failed in the last 24 hours.
 *
 * Never `fail`: an old failure does not mean the installation is broken.
 */
class FailedJobsCheck implements DoctorCheck
{
    /** DoctorCommand's hard-timeout signal; it reports the timeout itself. */
    private const TIMEOUT_SIGNAL = '__doctor_check_timeout__';

    public function name(): string
    {
        return (string) __('sk-doctor.failed_jobs.name');
    }

    public function run(): DoctorReport
    {
        if (! FailedJobs::storedInDatabase()) {
            return DoctorReport::ok($this->name(), (string) __('sk-doctor.failed_jobs.not_database', [
                'driver' => (string) (config('queue.failed.driver') ?? 'null'),
            ]));
        }

        try {
            $model = new FailedJob;

            if (! Schema::connection($model->getConnectionName())->hasTable($model->getTable())) {
                return DoctorReport::criticalWarning(
                    $this->name(),
                    (string) __('sk-doctor.failed_jobs.table_missing', ['table' => $model->getTable()]),
                    (string) __('sk-doctor.failed_jobs.table_missing_hint')
                );
            }

            $total = FailedJob::query()->count();
            $recent = FailedJob::query()->where('failed_at', '>=', now()->subDay())->count();
        } catch (Throwable $e) {
            if ($e->getMessage() === self::TIMEOUT_SIGNAL) {
                throw $e;
            }

            return DoctorReport::criticalWarning(
                $this->name(),
                (string) __('sk-doctor.failed_jobs.error', ['error' => $e->getMessage()]),
                (string) __('sk-doctor.failed_jobs.error_hint')
            );
        }

        if ($recent > 0) {
            return DoctorReport::criticalWarning(
                $this->name(),
                (string) __('sk-doctor.failed_jobs.recent', ['recent' => $recent, 'total' => $total]),
                (string) __('sk-doctor.failed_jobs.recent_hint')
            );
        }

        return DoctorReport::ok($this->name(), (string) __('sk-doctor.failed_jobs.none_recent', ['total' => $total]));
    }
}
