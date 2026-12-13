<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Lvntr\StarterKit\Domain\Storage\Actions\PurgeSourceAction;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Throwable;

/**
 * Deletes the source copies after a migrated and verified storage move —
 * the engine's only destructive step. Without --dry-run it always asks for
 * confirmation, and in a production-like environment it additionally needs
 * --force; the action's own preconditions still apply on top. Exits 1 on a
 * refusal or when any source object had to be kept.
 */
class StoragePurgeSourceCommand extends Command
{
    protected $signature = 'sk:storage-purge-source
        {--source= : Disk the media was migrated from (its copies are deleted)}
        {--target= : Disk the media was migrated to and verified on}
        {--dry-run : Report what would be deleted without deleting anything}
        {--force : Required, in addition to the confirmation, in production}';

    protected $description = 'Delete the source copies of media that were migrated to and verified on another disk.';

    private const KEPT_KEYS_SHOWN = 50;

    public function handle(PurgeSourceAction $purge): int
    {
        $source = $this->stringOption('source');
        $target = $this->stringOption('target');

        if ($source === null || $target === null) {
            $this->components->error('Both --source and --target are required.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun) {
            if ($this->isProductionLikeEnvironment() && ! $this->option('force')) {
                $this->components->error(
                    'This environment looks like production. Purging deletes the source copies permanently; '
                    .'re-run with --force (you will still be asked to confirm), or use --dry-run first.'
                );

                return self::FAILURE;
            }

            if (! $this->confirm("Permanently delete the copies on [{$source}] that [{$target}] holds? This cannot be undone.", false)) {
                $this->components->warn('Cancelled. Nothing was deleted.');

                return self::FAILURE;
            }
        }

        try {
            $report = $purge->execute($source, $target, $dryRun);
        } catch (StorageMigrationException $e) {
            $this->components->error("[{$e->reason}] {$e->getMessage()}");

            return self::FAILURE;
        } catch (Throwable $e) {
            // Not a refusal: the purge stopped part-way. Only keys proven
            // redundant were deleted, so a rerun is safe.
            $this->components->error('The purge stopped part-way: '.$e->getMessage().' Rerunning it is safe.');

            return self::FAILURE;
        }

        $this->components->twoColumnDetail($dryRun ? 'would delete' : 'deleted', (string) $report->deleted);
        $this->components->twoColumnDetail('kept', (string) $report->kept);

        if ($report->keptKeys !== []) {
            $this->newLine();
            $this->line('  Kept on the source (the target holds no equal copy, or the delete failed):');

            foreach (array_slice($report->keptKeys, 0, self::KEPT_KEYS_SHOWN) as $key) {
                $this->line("  - {$key}");
            }

            if (count($report->keptKeys) > self::KEPT_KEYS_SHOWN) {
                $this->line('  … and '.(count($report->keptKeys) - self::KEPT_KEYS_SHOWN).' more.');
            }
        }

        if ($report->kept > 0) {
            $this->components->error("{$report->kept} source object(s) were kept.");

            return self::FAILURE;
        }

        $this->components->info($dryRun ? 'Dry run: nothing was deleted.' : 'Source purged.');

        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Mirrors EncryptionKeyCommand::isProductionLikeEnvironment(): `prod` as a
     * case-insensitive substring, so `prod-eu` trips the guard too. Broader is
     * the right direction for a guard whose failure mode is deleted data.
     */
    private function isProductionLikeEnvironment(): bool
    {
        return str_contains(strtolower((string) $this->laravel->environment()), 'prod');
    }
}
