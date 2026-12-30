<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

use Lvntr\StarterKit\Console\Doctor\DoctorCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;
use Lvntr\StarterKit\Domain\Backup\BackupArchives;
use Throwable;

/**
 * Reports the age of the newest spatie/laravel-backup archive.
 *
 * BackupArchives lists the disks without Spatie's own API, so the check runs —
 * and is testable — without the package installed.
 *
 * Never `fail`: a remote backup disk being unreachable must not break doctor.
 */
class BackupStatusCheck implements DoctorCheck
{
    private const MAX_AGE_CHECK = 'Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays';

    /** DoctorCommand's hard-timeout signal; must not be swallowed per disk. */
    private const TIMEOUT_SIGNAL = '__doctor_check_timeout__';

    public function name(): string
    {
        return (string) __('sk-doctor.backup_status.name');
    }

    public function run(): DoctorReport
    {
        if (! $this->backupInstalled()) {
            return DoctorReport::ok($this->name(), (string) __('sk-doctor.backup_status.not_installed'));
        }

        $backupName = (string) config('backup.backup.name');
        $disks = (array) config('backup.backup.destination.disks', []);
        $archives = app(BackupArchives::class);
        $newest = null;

        foreach ($disks as $disk) {
            try {
                foreach ($archives->onDisk((string) $disk) as $archive) {
                    $newest = max($newest ?? 0, $archive->timestamp);
                }
            } catch (Throwable $e) {
                // Flysystem wraps whatever is thrown while it lists.
                for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                    if ($cause->getMessage() === self::TIMEOUT_SIGNAL) {
                        throw $cause;
                    }
                }

                return DoctorReport::criticalWarning(
                    $this->name(),
                    (string) __('sk-doctor.backup_status.disk_error', ['disk' => (string) $disk, 'error' => $e->getMessage()]),
                    (string) __('sk-doctor.backup_status.disk_error_hint')
                );
            }
        }

        if ($newest === null) {
            return DoctorReport::criticalWarning(
                $this->name(),
                (string) __('sk-doctor.backup_status.none', ['disks' => implode(', ', array_map('strval', $disks))]),
                (string) __('sk-doctor.backup_status.none_hint')
            );
        }

        $maxAgeDays = $this->maxAgeDays($backupName);
        $last = now()->setTimestamp($newest);

        if ($last->lt(now()->subDays($maxAgeDays))) {
            return DoctorReport::criticalWarning(
                $this->name(),
                (string) __('sk-doctor.backup_status.stale', ['date' => $last->toDateTimeString(), 'days' => $maxAgeDays]),
                (string) __('sk-doctor.backup_status.stale_hint')
            );
        }

        return DoctorReport::ok(
            $this->name(),
            (string) __('sk-doctor.backup_status.fresh', ['date' => $last->toDateTimeString()])
        );
    }

    /**
     * Overridable so tests can exercise the listing logic without the package.
     */
    protected function backupInstalled(): bool
    {
        return app(BackupArchives::class)->installed();
    }

    /**
     * The MaximumAgeInDays threshold of the monitor_backups entry watching this
     * backup name; 1 day (Spatie's shipped default) when none is configured.
     */
    private function maxAgeDays(string $backupName): int
    {
        foreach ((array) config('backup.monitor_backups', []) as $monitor) {
            if (! is_array($monitor) || ($monitor['name'] ?? null) !== $backupName) {
                continue;
            }

            $value = $monitor['health_checks'][self::MAX_AGE_CHECK] ?? null;

            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return 1;
    }
}
