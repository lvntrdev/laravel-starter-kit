<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Lvntr\StarterKit\StarterKitServiceProvider;

/**
 * The stub hash registry (hashes.json) and its `--adopt` repair path.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait MaintainsHashRegistry
{
    /**
     * Save hashes of published stub files for update tracking.
     *
     * v13.5.0+: Only app-owned skeleton stubs are tracked. Vendor-runtime files
     * (Domain/FileManager, Domain/Shared, Traits, Helpers/sk-helpers.php,
     * Http/Responses/ApiResponse.php, Http/Middleware/CheckResourcePermission.php,
     * Exceptions/ApiException.php) are NOT in the stubs directory and therefore
     * never appear in this registry. They run from vendor and need no tracking.
     */
    private function saveStubHashes(): void
    {
        $this->writeHashRegistry($this->buildStubHashRegistry()['hashes']);
    }

    /**
     * Configured location of the published-file hash registry. Single accessor
     * so the install path, the re-install guard and --adopt can never drift onto
     * different files.
     */
    private function hashRegistryPath(): string
    {
        return config('starter-kit.published_hashes', storage_path('starter-kit/hashes.json'));
    }

    /**
     * Read the registry once. A malformed or absent file reads as "no records",
     * which makes every path untracked — the publish loop then behaves exactly
     * as it did before hash tracking existed rather than failing the install.
     *
     * @return array<string, mixed>
     */
    private function loadHashRegistry(): array
    {
        $path = $this->hashRegistryPath();

        if (! $this->files->exists($path)) {
            return [];
        }

        $data = json_decode($this->files->get($path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Look a path up in the registry, tolerating the separator form it was
     * written with.
     *
     * The registry is keyed by SplFileInfo::getRelativePathname(), which uses
     * DIRECTORY_SEPARATOR — identical to the normalised form on POSIX, but
     * backslashed on Windows, where a registry written by an older run would
     * then read as "no record" for every single file and the overwrite guard
     * would never fire. Checking both forms costs one array lookup and removes
     * the whole class of silent mis-keying.
     *
     * @param  array<string, mixed>  $registry
     */
    private function registryRecordFor(array $registry, string $normalizedPath): ?string
    {
        $record = $registry[$normalizedPath] ?? null;

        if ($record === null && DIRECTORY_SEPARATOR !== '/') {
            $record = $registry[str_replace('/', DIRECTORY_SEPARATOR, $normalizedPath)] ?? null;
        }

        return is_string($record) ? $record : null;
    }

    /**
     * Build the registry contents from the shipped stubs against what is
     * currently on disk, plus the counts that describe the result.
     *
     * This is the ONE definition of the registry's semantics — a stub whose
     * target exists is recorded under the hash of the STUB (what we shipped, so
     * sk:update can later tell a consumer edit from an untouched file), a stub
     * excluded by a flag gets the '__skipped__' sentinel, and a stub whose
     * target is absent is left out entirely so sk:update treats it as new.
     * Both saveStubHashes() and --adopt go through here, which is what makes
     * "--adopt writes the same registry a successful install would" true by
     * construction rather than by a second implementation agreeing.
     *
     * @return array{hashes: array<string, string>, adopted: int, missing: int, skipped: int}
     */
    private function buildStubHashRegistry(): array
    {
        // Ownership stamps outlive a registry rebuild: sk:eject (run by the
        // first install itself for User + Role) marks the copied runtime
        // '__ejected__', and dropping that here would make sk:update read the
        // kit's own eject as a stale app copy shadowing vendor.
        $hashes = array_filter(
            $this->loadHashRegistry(),
            fn (mixed $record): bool => $record === '__ejected__',
        );
        $adopted = 0;
        $missing = 0;
        $skippedCount = 0;

        $stubsPath = StarterKitServiceProvider::stubsPath();
        $skipPaths = $this->getSkipPaths();

        foreach ($this->files->allFiles($stubsPath, true) as $file) {
            $relativePath = $file->getRelativePathname();
            $normalizedPath = str_replace('\\', '/', $relativePath);
            $targetPath = base_path($relativePath);

            // Build/generated/junk files are never published and never tracked —
            // skip entirely so the hash registry does not fill with node_modules etc.
            if ($this->isIgnoredStubFile($normalizedPath)) {
                continue;
            }

            // Mark explicitly-skipped paths (e.g. --without-ai-skill) so sk:update
            // knows not to re-add them. Mirrors the '__deleted__' sentinel pattern.
            $skipped = false;
            foreach ($skipPaths as $skipPath) {
                if (str_starts_with($normalizedPath, $skipPath)) {
                    $skipped = true;
                    break;
                }
            }

            if ($skipped) {
                $hashes[$relativePath] = '__skipped__';
                $skippedCount++;

                continue;
            }

            if ($this->files->exists($targetPath)) {
                // Store STUB hash — this is what we shipped, used to detect user modifications
                $hashes[$relativePath] = md5_file($file->getPathname());
                $adopted++;

                continue;
            }

            $missing++;
        }

        $hashes['_format'] = 'v2';

        return [
            'hashes' => $hashes,
            'adopted' => $adopted,
            'missing' => $missing,
            'skipped' => $skippedCount,
        ];
    }

    /**
     * Persist the registry, creating storage/starter-kit on demand.
     *
     * Atomic (temp file in the same directory, flushed, then renamed) because a
     * truncated registry is the most expensive failure this command can leave
     * behind: sk:update reads it to tell consumer-owned files from removable
     * ones, so half a registry reads as "these paths were never published" and
     * the next update decides accordingly. A crash mid-write must leave the old
     * registry or the new one, never something in between. A write that cannot
     * complete throws, so it fails the install instead of vanishing.
     *
     * @param  array<string, string>  $hashes
     */
    private function writeHashRegistry(array $hashes): void
    {
        $this->atomicPut(
            $this->hashRegistryPath(),
            json_encode($hashes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * Copy an existing registry aside before it is replaced, returning the
     * backup path (null when there was nothing to back up).
     *
     * The registry is the only record of which files the kit published and what
     * it shipped for each. Replacing it with a rebuild is a judgement call about
     * files the operator may have edited, so the previous state stays on disk —
     * a rebuild that guessed wrong is then one `mv` away from being undone.
     * The counter defends the same-second re-run: silently overwriting the first
     * backup would destroy exactly the copy the operator would restore from.
     */
    private function backupHashRegistry(string $path): ?string
    {
        if (! $this->files->exists($path)) {
            return null;
        }

        $stamp = date('Ymd-His');
        $backup = $path.'.bak-'.$stamp;

        $suffix = 1;
        while ($this->files->exists($backup)) {
            $backup = $path.'.bak-'.$stamp.'-'.$suffix;
            $suffix++;
        }

        $this->files->copy($path, $backup);

        return $backup;
    }

    /**
     * Rebuild the hash registry for an application the kit is already installed
     * into, WITHOUT copying a single file.
     *
     * This is the recovery path out of the fail-closed stop. The registry is
     * git-ignored, so losing it is routine — a stateless deploy, a fresh clone,
     * a cleared storage/ tree — and before this command the only ways forward
     * were to hand-write the file or to let sk:install publish over a live
     * application. It writes exactly one path (the registry, after backing up
     * whatever was there): no stub is copied, no migration runs, no .env is
     * read or written, no seeder and no npm step is reached.
     */
    private function adoptExistingInstall(): int
    {
        $this->newLine();
        $this->line('  <fg=cyan;options=bold>Lvntr Starter Kit — adopt an existing installation</>');
        $this->newLine();
        $this->line('  <fg=gray>Rebuilds the published-file registry from the shipped stubs for every</>');
        $this->line('  <fg=gray>target that already exists on disk.</>');
        $this->line('  <fg=gray>No file is copied, no migration runs, no .env is touched.</>');
        $this->newLine();

        // The zero-count guard below cannot carry this decision on its own. The
        // kit ships `app/Models/User.php` and `app/Providers/AppServiceProvider.php`,
        // and a stock Laravel application already has both, so a never-installed
        // app adopts two files and sails past a count check. The evidence that
        // this app was really installed is the same marker set the fail-closed
        // stop reads, so --adopt reads it too.
        $markers = $this->detectExistingApp();

        if ($markers === []) {
            $this->components->error('Nothing to adopt — this application does not look like it has the kit installed.');
            $this->newLine();
            $this->line('  <fg=gray>--adopt rebuilds the registry for an app that WAS installed and lost it.</>');
            $this->line('  <fg=gray>Writing one here would mark this app as installed and permanently skip the</>');
            $this->line('  <fg=gray>first-install steps it has never had.</>');
            $this->components->twoColumnDetail(
                '<fg=cyan>php artisan sk:install</>',
                '<fg=gray>this application is not installed yet</>',
            );
            $this->newLine();

            return self::FAILURE;
        }

        $this->line('  <fg=yellow>Evidence this application was installed:</>');
        foreach ($markers as $marker) {
            $this->line('    <fg=green>•</> <fg=white>'.$marker.'</>');
        }
        $this->newLine();

        $registry = $this->buildStubHashRegistry();
        $path = $this->hashRegistryPath();

        $this->components->twoColumnDetail(
            '<fg=green>Adopted</>',
            $registry['adopted'].' published file(s) found on disk',
        );
        $this->components->twoColumnDetail(
            '<fg=yellow>Missing</>',
            $registry['missing'].' stub target(s) absent (sk:update will treat them as new)',
        );
        $this->components->twoColumnDetail(
            '<fg=gray>Skipped</>',
            $registry['skipped'].' stub path(s) excluded by flags',
        );

        // Adopting nothing is not a harmless no-op: a registry listing zero
        // published files still EXISTS, and its existence is what makes
        // isFirstInstall() false. Writing one onto an app that was never
        // installed would permanently deny it the first-install path (env
        // seeding, User/Role eject) with no error to explain why.
        if ($registry['adopted'] === 0) {
            $this->newLine();
            $this->components->error('Nothing to adopt — no published kit file was found in this application.');
            $this->newLine();
            $this->line('  <fg=gray>Writing an empty registry would mark this app as installed and permanently</>');
            $this->line('  <fg=gray>skip the first-install steps it has never had.</>');
            $this->components->twoColumnDetail(
                '<fg=cyan>php artisan sk:install</>',
                '<fg=gray>this application is not installed yet</>',
            );
            $this->newLine();

            return self::FAILURE;
        }

        if ($this->dryRun) {
            $this->newLine();
            $this->components->info('Dry run — nothing was written.');
            $this->newLine();
            $this->line('  <fg=gray>Would write:  '.$path.'</>');

            if ($this->files->exists($path)) {
                $this->line('  <fg=gray>Would back up the current registry alongside it first.</>');
            }

            $this->newLine();

            return self::SUCCESS;
        }

        $backup = $this->backupHashRegistry($path);

        $this->writeHashRegistry($registry['hashes']);

        $this->newLine();

        if ($backup !== null) {
            $this->components->twoColumnDetail('<fg=gray>Backed up</>', $backup);
        }

        $this->components->info('Registry rebuilt: '.$path);
        $this->newLine();
        $this->line('  <fg=gray>Nothing else on disk was touched.</>');
        $this->line('  <fg=gray>From here use <fg=cyan>php artisan sk:update</> to take new kit versions.</>');
        $this->newLine();

        return self::SUCCESS;
    }
}
