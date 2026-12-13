<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;

/**
 * Drives a storage migration (or a verify) run from the command line, chunk
 * by chunk, without a queue worker. Resumes the active run when it is the
 * same mode + disks. The exit code is the evidence a script can rely on:
 * 0 only when the run finished `completed`.
 */
class StorageMigrateCommand extends Command
{
    protected $signature = 'sk:storage-migrate
        {--from= : Source disk to migrate media from (requires --to)}
        {--to= : Target disk to migrate media to (requires --from)}
        {--verify= : Verify every media row on this disk instead of migrating}
        {--chunk=100 : Media rows processed per step (minimum 1)}';

    protected $description = 'Migrate every media file to another disk, or verify the media on a disk.';

    private const REPORT_ROWS = 20;

    public function handle(StorageMigrationRunner $runner): int
    {
        $from = $this->stringOption('from');
        $to = $this->stringOption('to');
        $verify = $this->stringOption('verify');

        $migrating = $from !== null || $to !== null;

        if ($migrating === ($verify !== null) || ($migrating && ($from === null || $to === null))) {
            $this->components->error('Pass exactly one of: --from together with --to (migrate), or --verify=<disk>.');

            return self::FAILURE;
        }

        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT);

        if ($chunk === false || $chunk < 1) {
            $this->components->error('--chunk must be a whole number of at least 1.');

            return self::FAILURE;
        }

        try {
            $run = $verify !== null
                ? $runner->begin(StorageMigrationRun::MODE_VERIFY, null, $verify, null)
                : $runner->begin(StorageMigrationRun::MODE_MIGRATE, $from, (string) $to, null);

            if (! $run->wasRecentlyCreated) {
                $this->components->info("Resuming active run #{$run->id} ({$run->processed} of {$run->total} rows already processed).");
            }

            $bar = $this->output->createProgressBar(max($run->total, $run->processed));
            $bar->setProgress($run->processed);

            while (! $runner->runChunk($run, $chunk)) {
                $run->refresh();
                $bar->setMaxSteps(max($bar->getMaxSteps(), $run->processed));
                $bar->setProgress($run->processed);
            }

            $run->refresh();
            $bar->setMaxSteps(max($bar->getMaxSteps(), $run->processed));
            $bar->setProgress($run->processed);
            $bar->finish();
            $this->newLine(2);
        } catch (StorageMigrationException $e) {
            $this->components->error("[{$e->reason}] {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->printSummary($run);

        if ($run->status === StorageMigrationRun::STATUS_COMPLETED) {
            $this->components->info("Run #{$run->id} completed.");

            return self::SUCCESS;
        }

        $this->components->error("Run #{$run->id} finished with status [{$run->status}].".(filled($run->error) ? " {$run->error}" : ''));

        return self::FAILURE;
    }

    private function printSummary(StorageMigrationRun $run): void
    {
        $counters = [
            'status' => $run->status,
            'total' => $run->total,
            'processed' => $run->processed,
            'migrated' => $run->migrated,
            'skipped' => $run->skipped,
            'missing' => $run->missing,
            'mismatched' => $run->mismatched,
            'failed' => $run->failed,
        ];

        if ($run->mode === StorageMigrationRun::MODE_MIGRATE) {
            $counters['remaining_on_source'] = $run->remaining_on_source ?? '-';
        }

        foreach ($counters as $label => $value) {
            $this->components->twoColumnDetail($label, (string) $value);
        }

        $report = $run->report ?? [];

        if ($report === []) {
            return;
        }

        $this->newLine();
        $this->table(
            ['media_id', 'status', 'key', 'message'],
            array_map(fn (array $row): array => [
                (string) ($row['media_id'] ?? ''),
                (string) ($row['status'] ?? ''),
                (string) ($row['key'] ?? ''),
                (string) ($row['message'] ?? ''),
            ], array_slice($report, 0, self::REPORT_ROWS)),
        );

        $problems = $run->missing + $run->mismatched + $run->failed;

        if ($problems > self::REPORT_ROWS) {
            $this->line('  … and '.($problems - self::REPORT_ROWS).' more problem row(s).');
        }
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
