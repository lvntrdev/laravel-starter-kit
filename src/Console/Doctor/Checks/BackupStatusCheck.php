<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Doctor\Checks;

use Illuminate\Support\Facades\Storage;
use Lvntr\StarterKit\Console\Doctor\DoctorCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorReport;
use Throwable;

/**
 * Reports the age of the newest spatie/laravel-backup archive.
 *
 * The archives are listed through the Storage facade (`{backup.name}/*.zip` on
 * each `backup.backup.destination.disks` disk, the layout Spatie's
 * BackupDestination writes) rather than through Spatie's own API, so the check
 * runs — and is testable — without the package installed.
 *
 * Never `fail`: a remote backup disk being unreachable must not break doctor.
 */
class BackupStatusCheck implements DoctorCheck
{
    private const PROVIDER = 'Spatie\Backup\BackupServiceProvider';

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
        $newest = null;

        foreach ($disks as $disk) {
            try {
                foreach (Storage::disk((string) $disk)->allFiles($backupName) as $file) {
                    if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'zip') {
                        continue;
                    }

                    $newest = max($newest ?? 0, Storage::disk((string) $disk)->lastModified($file));
                }
            } catch (Throwable $e) {
                if ($e->getMessage() === self::TIMEOUT_SIGNAL) {
                    throw $e;
                }

                return DoctorReport::warn(
                    $this->name(),
                    (string) __('sk-doctor.backup_status.disk_error', ['disk' => (string) $disk, 'error' => $e->getMessage()]),
                    (string) __('sk-doctor.backup_status.disk_error_hint')
                );
            }
        }

        if ($newest === null) {
            return DoctorReport::warn(
                $this->name(),
                (string) __('sk-doctor.backup_status.none', ['disks' => implode(', ', array_map('strval', $disks))]),
                (string) __('sk-doctor.backup_status.none_hint')
            );
        }

        $maxAgeDays = $this->maxAgeDays($backupName);
        $last = now()->setTimestamp($newest);

        if ($last->lt(now()->subDays($maxAgeDays))) {
            return DoctorReport::warn(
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
     * Installed = Spatie's provider is autoloadable AND its config is loaded.
     * Overridable so tests can exercise the listing logic without the package.
     */
    protected function backupInstalled(): bool
    {
        return class_exists(self::PROVIDER) && filled(config('backup.backup.name'));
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
