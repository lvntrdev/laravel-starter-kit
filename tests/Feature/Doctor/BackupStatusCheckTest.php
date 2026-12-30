<?php

/*
|--------------------------------------------------------------------------
| BackupStatusCheck — newest spatie/laravel-backup archive age
|--------------------------------------------------------------------------
|
| The package is not installed in the test app, so only the installed
| detection is overridden; the listing/age logic runs for real against
| Storage::fake disks.
|
*/

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Lvntr\StarterKit\Console\Doctor\Checks\BackupStatusCheck;
use Lvntr\StarterKit\Console\Doctor\DoctorStatus;

function installedBackupCheck(): BackupStatusCheck
{
    return new class extends BackupStatusCheck
    {
        protected function backupInstalled(): bool
        {
            return true;
        }
    };
}

beforeEach(function () {
    config([
        'backup.backup.name' => 'sk-app',
        'backup.backup.destination.disks' => ['backups'],
        'backup.monitor_backups' => [],
    ]);

    Storage::fake('backups');
});

it('reports ok when spatie/laravel-backup is not installed', function () {
    $report = (new BackupStatusCheck)->run();

    expect($report->status)->toBe(DoctorStatus::Ok)
        ->and($report->message)->toContain('not installed');
});

it('reports ok for a backup newer than the default one-day maximum age', function () {
    Storage::disk('backups')->put('sk-app/2026-12-05-01-00-00.zip', 'zip');

    $report = installedBackupCheck()->run();

    expect($report->status)->toBe(DoctorStatus::Ok);
});

it('warns when the newest backup is older than the default one-day maximum age', function () {
    Storage::disk('backups')->put('sk-app/old.zip', 'zip');

    $this->travel(2)->days();

    $report = installedBackupCheck()->run();

    expect($report->status)->toBe(DoctorStatus::Warn)
        ->and($report->critical)->toBeTrue()
        ->and($report->message)->toContain('1-day maximum age');
});

it('takes the maximum age from the matching monitor_backups health check', function () {
    config(['backup.monitor_backups' => [[
        'name' => 'sk-app',
        'disks' => ['backups'],
        'health_checks' => ['Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays' => 3],
    ]]]);

    Storage::disk('backups')->put('sk-app/recent-enough.zip', 'zip');

    $this->travel(2)->days();

    expect(installedBackupCheck()->run()->status)->toBe(DoctorStatus::Ok);
});

it('warns when no backup archive exists', function () {
    // Non-zip files and archives of another backup name do not count.
    Storage::disk('backups')->put('sk-app/notes.txt', 'x');
    Storage::disk('backups')->put('other-app/backup.zip', 'zip');

    $report = installedBackupCheck()->run();

    expect($report->status)->toBe(DoctorStatus::Warn)
        ->and($report->critical)->toBeTrue()
        ->and($report->hint)->toContain('backup:run');
});

it('picks the newest archive across all destination disks', function () {
    config(['backup.backup.destination.disks' => ['backups', 'offsite']]);
    Storage::fake('offsite');

    // Fake disks are real local directories, so file mtimes follow the wall
    // clock, not travel(); age the older archive explicitly.
    Storage::disk('backups')->put('sk-app/old.zip', 'zip');
    touch(Storage::disk('backups')->path('sk-app/old.zip'), now()->subDays(3)->getTimestamp());
    Storage::disk('offsite')->put('sk-app/new.zip', 'zip');

    expect(installedBackupCheck()->run()->status)->toBe(DoctorStatus::Ok);
});

it('warns instead of failing when a destination disk errors', function () {
    config(['backup.backup.destination.disks' => ['missing-disk']]);

    $report = installedBackupCheck()->run();

    expect($report->status)->toBe(DoctorStatus::Warn)
        ->and($report->critical)->toBeTrue()
        ->and($report->message)->toContain('missing-disk');
});

it('is addressable via sk:doctor --only=backup-status', function () {
    Artisan::call('sk:doctor', ['--json' => true, '--only' => 'backup-status']);
    $decoded = json_decode(Artisan::output(), true);

    expect($decoded['checks'])->toHaveCount(1)
        ->and($decoded['checks'][0]['name'])->toBe('Backup Status')
        ->and($decoded['checks'][0]['status'])->toBe('ok');
});
