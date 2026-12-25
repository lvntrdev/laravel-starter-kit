<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Update;

use Lvntr\StarterKit\Console\Commands\UpdateCommand;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Support\DocsLink;
use Lvntr\StarterKit\Support\KitDependencies;
use Lvntr\StarterKit\Support\KitVersion;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\spin;

/**
 * What the operator sees after the update: summary, notices, JSON report, missing packages.
 *
 * Part of {@see UpdateCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait ReportsUpdate
{
    /**
     * Print an informational notice about vendor-resident paths that are still
     * present in the application. Shown only when at least one such path exists.
     * No automatic cleanup is performed — the user decides.
     */
    private function printVendorResidentNotice(): void
    {
        $present = [];
        $hashes = $this->loadHashRegistry();

        foreach (self::VENDOR_RESIDENT_PATHS as $path) {
            $target = base_path($path);

            if (str_ends_with($path, '/')) {
                if ($this->files->isDirectory($target) && ! $this->isEjectedDirectory($path, $hashes)) {
                    $present[] = $path;
                }
            } else {
                $stub = StarterKitServiceProvider::stubsPath($path);

                // A file the kit itself ships as a stub (the thin
                // App\Exceptions\ApiException subclass) shadows nothing while untouched.
                if ($this->files->exists($target)
                    && ! ($this->files->exists($stub) && $this->filesAreIdentical($stub, $target))) {
                    $present[] = $path;
                }
            }
        }

        if (empty($present)) {
            return;
        }

        $this->newLine();
        $this->components->warn('v13.5.0+: package runtime is vendor-resident, but these app copies still SHADOW it (your copy wins):');
        $this->newLine();

        foreach ($present as $path) {
            $this->line("  <fg=yellow>•</> {$path}");
        }

        $this->newLine();
        $this->line('  <fg=gray>While these app copies exist they WIN: the alias-skip override (StarterKitServiceProvider)</>');
        $this->line('  <fg=gray>binds the vendor class only where NO app copy exists, so the kit keeps running your</>');
        $this->line('  <fg=gray>copy and vendor bugfixes do NOT reach it. To adopt the vendor version, delete the</>');
        $this->line('  <fg=gray>files you have NOT customized (keep any you have intentionally edited).</>');

        // Translations follow the SAME app-wins rule, via a different mechanism
        // (translation override rather than class alias): a customized
        // app/lang/sk-*.php also wins, so deleting it reverts that string to the
        // vendor default.
        if (collect($present)->contains(fn (string $path): bool => str_starts_with($path, 'lang/'))) {
            $this->line('  <fg=gray>Same rule for lang/.../sk-*.php (translation override): deleting a customized copy</>');
            $this->line('  <fg=gray>reverts that string to the vendor default.</>');
        }

        $this->line('  <fg=gray>See: '.DocsLink::to('migrate-existing-project-to-vendor.md').'</>');
        $this->newLine();
    }

    /**
     * Ejected files the update left alone although the package version differs.
     * The first install ejects User and Role, so a fix there reaches no app by itself.
     */
    private function printEjectedDriftNotice(): void
    {
        $drifted = [];

        foreach ($this->loadHashRegistry() as $path => $record) {
            $path = str_replace('\\', '/', (string) $path);

            if ($record !== '__ejected__' || ! str_starts_with($path, 'app/') || ! str_ends_with($path, '.php')) {
                continue;
            }

            $vendor = dirname(__DIR__, 5).'/src/'.substr($path, 4);
            $copy = base_path($path);

            // Ejecting rewrites the namespace, so it does not count as a difference.
            if ($this->files->exists($vendor) && $this->files->exists($copy)
                && str_replace('Lvntr\\StarterKit\\', 'App\\', $this->files->get($vendor)) !== str_replace('Lvntr\\StarterKit\\', 'App\\', $this->files->get($copy))) {
                $drifted[] = $path;
            }
        }

        if ($drifted === []) {
            return;
        }

        $this->newLine();
        $this->components->warn('These ejected files differ from the package version. Your copy runs, so fixes in the package do not reach it:');

        foreach ($drifted as $path) {
            $this->line("  <fg=yellow>•</> {$path}");
        }

        $this->line('  <fg=gray>Compare them with vendor/lvntr/laravel-starter-kit/src/ (same path below app/).</>');
        $this->newLine();
    }

    /**
     * Print the update summary.
     */
    private function printSummary(bool $dryRun): void
    {
        $prefix = $dryRun ? '[DRY RUN] ' : '';

        $hasChanges = ! empty($this->updated) || ! empty($this->added) || ! empty($this->removed) || ! empty($this->skipped) || ! empty($this->untracked) || ! empty($this->preservedDeprecated) || ! empty($this->safePathConflicts);

        if (! $hasChanges) {
            $this->components->info($prefix.'Everything is up to date!');

            return;
        }

        if (! empty($this->updated)) {
            $this->components->twoColumnDetail("<fg=green>{$prefix}Updated</>", count($this->updated).' files');
            foreach ($this->updated as $path) {
                $this->line("  <fg=green>↻</> {$path}");
            }
        }

        if (! empty($this->added)) {
            $this->newLine();
            $this->components->twoColumnDetail("<fg=blue>{$prefix}Added</>", count($this->added).' new files');
            foreach ($this->added as $path) {
                $this->line("  <fg=blue>+</> {$path}");
            }
        }

        if (! empty($this->removed)) {
            $this->newLine();
            $this->components->twoColumnDetail("<fg=red>{$prefix}Removed</>", count($this->removed).' deprecated files');
            foreach ($this->removed as $path) {
                $this->line("  <fg=red>-</> {$path}");
            }
        }

        if (! empty($this->preservedDeprecated)) {
            $this->newLine();
            $this->components->warn('These files now ship from vendor but were left in place as consumer-owned (their module group was preserved):');
            foreach ($this->preservedDeprecated as $path) {
                $this->line("  <fg=yellow>!</> {$path}");
            }
            $this->newLine();
            $this->line('  <fg=gray>A module is migrated as one group: if any file in it was customized (or is untracked), the WHOLE group stays</>');
            $this->line('  <fg=gray>consumer-owned — including files you did NOT change. This is required because the vendor controller calls its</>');
            $this->line('  <fg=gray>own (vendor) FormRequests and vendor Vue pages import sibling components by relative path, so a half-migrated</>');
            $this->line('  <fg=gray>module would skip your hardened request or break the build. For a customized controller/Vue page your copy still</>');
            $this->line('  <fg=gray>wins (alias skip / app.ts app-first); a preserved-but-unchanged file is just held with its group, not "winning".</>');
            $this->line('  <fg=gray>Run `sk:eject <module>` to own the module cleanly, or migrate your edits and delete the copies. The theme build</>');
            $this->line('  <fg=gray>tooling now also ships from vendor (resources/js/theme/). Use --force to remove these copies regardless of edits.</>');
        }

        // Show untracked files (dry-run: not yet resolved; normal: already resolved into updated/skipped)
        if ($dryRun && ! empty($this->untracked)) {
            $this->newLine();
            $this->components->twoColumnDetail('<fg=magenta>Untracked</>', count($this->untracked).' files need review');
            foreach ($this->untracked as $path) {
                $this->line("  <fg=magenta>?</> {$path}");
            }
            $this->newLine();
            $this->line('  <fg=gray>Run without --dry-run to choose which files to update.</>');
        }

        if (! empty($this->safePathConflicts)) {
            $this->newLine();
            $this->components->warn('These files ship with the package but YOUR copy differs — they were NOT overwritten:');
            foreach ($this->safePathConflicts as $path) {
                $this->line("  <fg=yellow>~</> {$path}");
            }
            $this->newLine();
            $this->line('  <fg=gray>The kit keeps these in sync with its own constants, so a preserved copy goes stale: config/permission-resources.php</>');
            $this->line('  <fg=gray>is type-hinted against the enum cases the package ships. Diff your file against the same relative path under</>');
            $this->line('  <fg=gray>vendor/lvntr/laravel-starter-kit/stubs/ and merge the new cases by hand, or re-run with --force to take the</>');
            $this->line('  <fg=gray>package version and DISCARD your edits.</>');
        }

        if (! empty($this->skipped)) {
            $this->newLine();
            $this->components->twoColumnDetail('<fg=yellow>Skipped</>', count($this->skipped).' user-modified files');
            foreach ($this->skipped as $path) {
                $this->line("  <fg=yellow>~</> {$path}");
            }
            $this->newLine();
            $this->line('  <fg=gray>Use --force to overwrite user-modified files.</>');
        }

        if (! $dryRun && (! empty($this->updated) || ! empty($this->added))) {
            $this->newLine();
            $this->components->warn('Run the following commands to apply frontend changes:');
            $this->line('  <fg=cyan>npm install && npm run build</>');

            if ($this->dependencyVersionsChanged) {
                $this->newLine();
                $this->line('  <fg=gray>This update moved dependency versions your package.json already carried. Your package-lock.json still</>');
                $this->line('  <fg=gray>pins the previous graph, and npm cannot always re-resolve one in place — if the install fails with</>');
                $this->line('  <fg=gray>ERESOLVE, drop the lockfile and the tree, then install again:</>');
                $this->line('  <fg=cyan>rm -rf node_modules package-lock.json && npm install && npm run build</>');
            }
        }
    }

    /**
     * Write the run summary as JSON for CI or for working through a preserved
     * file later. Every file the run did NOT overwrite carries the path of the
     * stub it diverged from, so `diff -u <path> <stub>` shows what it is missing.
     *
     * The diff itself is left out on purpose: the registry keeps only the hash
     * of the stub a file was installed from, not its contents, so a stub-vs-file
     * diff mixes the consumer's own edits with the release's changes.
     *
     * @param  list<string>  $failedSteps
     */
    private function writeJsonReport(string $path, bool $dryRun, array $failedSteps): void
    {
        $withStub = fn (array $paths): array => array_map(fn (string $p): array => [
            'path' => $p,
            'stub' => $this->relativeToApp(StarterKitServiceProvider::stubsPath($p)),
        ], $paths);

        $report = [
            'kit_version' => KitVersion::tag(),
            'dry_run' => $dryRun,
            'failed_steps' => $failedSteps,
            'updated' => $this->updated,
            'added' => $this->added,
            'removed' => $this->removed,
            'skipped' => $withStub($this->skipped),
            'safe_path_conflicts' => $withStub($this->safePathConflicts),
            'untracked' => $withStub($dryRun ? $this->untracked : []),
            'preserved_deprecated' => $this->preservedDeprecated,
        ];

        // Absolute (`/…`, `\…`, `C:\…`) as given; anything else is relative to the app root.
        $target = preg_match('#^([a-zA-Z]:)?[\\\\/]#', $path) === 1 ? $path : base_path($path);

        try {
            $this->ensureDirectoryExists(dirname($target));
            $this->atomicPut($target, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            $this->line("  <fg=gray>Report written to {$this->relativeToApp($target)}</>");
        } catch (\Throwable $e) {
            // The update itself already ran; a report that cannot be written is advisory.
            $this->components->warn('Update report could not be written: '.$e->getMessage());
        }
    }

    private function relativeToApp(string $path): string
    {
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    /**
     * Report kit-required Composer packages the consumer app does not have, and
     * offer to pull them in.
     *
     * A newer kit release can add a `require` entry that the consumer's
     * `composer.lock` predates (the app was updated with `--no-update`, a
     * package was removed by hand, or the lock drifted). The kit code that
     * depends on it then dies at runtime with an opaque "class not found", far
     * from the update that introduced it.
     *
     * Composer is only ever run after an explicit yes: `--dry-run`,
     * `--no-interaction` and any TTY-less session (CI, piped stdin) print the
     * command and start no process. The prompt's default is `false` for the
     * same reason — every fallback path a prompt can take here resolves to "do
     * not run". The exit code is untouched on both outcomes: this is advisory,
     * and a failed `composer update` is not a failed `sk:update`.
     */
    private function reportMissingDependencies(bool $dryRun): void
    {
        $missing = KitDependencies::missing();

        if ($missing === []) {
            return;
        }

        $command = [...$this->findComposerBinary(), ...KitDependencies::UPDATE_ARGS];
        $printable = implode(' ', $command);

        $this->newLine();
        $this->components->warn('Packages the kit requires are NOT installed: '.implode(', ', $missing));
        $this->line('  <fg=gray>Every kit feature that depends on them stays broken until they are installed.</>');

        // Same "is there anybody to ask?" test the install command uses before a
        // prompt (see InstallCommand::promptForRecipes()).
        $canPrompt = ! $dryRun
            && ! $this->option('no-interaction')
            && $this->input->isInteractive()
            && defined('STDIN')
            && stream_isatty(STDIN);

        if (! $canPrompt || ! confirm('Run `'.$printable.'` now?', default: false)) {
            $this->line('  <fg=cyan>'.$printable.'</>');

            return;
        }

        $installed = spin(
            fn (): bool => $this->runProcessStep($command, timeout: 300),
            'Installing missing packages...',
        );

        if ($installed) {
            $this->components->info('Missing packages are now installed.');

            return;
        }

        $this->components->warn($this->stepFailureDetail ?? '`composer update` failed.');
        $this->line('  <fg=gray>Run it by hand:</>');
        $this->line('  <fg=cyan>'.$printable.'</>');
        $this->stepFailureDetail = null;
    }
}
