<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Update;

use Lvntr\StarterKit\Console\Commands\Concerns\ComparesPublishedStubs;
use Lvntr\StarterKit\Console\Commands\UpdateCommand;
use Lvntr\StarterKit\StarterKitServiceProvider;

use function Laravel\Prompts\multiselect;

/**
 * Refreshing published stubs: safe paths, user-modifiable files, untracked and new files.
 *
 * Part of {@see UpdateCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait UpdatesPublishedFiles
{
    /**
     * Refresh the package-owned files listed in SAFE_UPDATE_PATHS.
     *
     * This loop used to copy the stub over whatever was on disk unless the two
     * files happened to be byte-identical — no registry lookup, no backup, no
     * prompt, and no line in the summary. A consumer who had added an ability
     * case to `app/Enums/PermissionEnum.php` therefore lost it on the next
     * `sk:update` and had no way to notice: the enum feeds
     * `config/permission-resources.php`, so the loss surfaces later as
     * permissions that no longer seed.
     *
     * The decision rule is now the SAME one every consumer-owned file already
     * gets from `updateModifiableFiles()` — the hash recorded at install/update
     * time is the only trusted "unmodified" signal:
     *
     *   - identical to the stub  → nothing to do
     *   - target missing         → copy (first install of that file)
     *   - `--force`              → copy, as documented
     *   - `__skipped__` record   → an install-time opt-out; honoured, untouched
     *   - hash === recorded      → provably untouched, copy
     *   - no record (or the file was re-created after a recorded deletion)
     *                            → untracked: routed to the same multiselect
     *                              prompt the rest of the update uses, because
     *                              guessing here is what caused the data loss
     *   - hash differs           → consumer-edited: PRESERVE and report
     *
     * Preserving does leave the copy stale, and stale is not free — the package
     * expects its own cases to exist. That is why a preserved safe path is
     * reported separately from the generic skip list, with the merge
     * instruction attached (`printSummary()`).
     */
    private function updateSafePaths(bool $force, bool $dryRun): void
    {
        $stubsPath = StarterKitServiceProvider::stubsPath();
        $hashes = $this->loadHashRegistry();

        foreach (self::SAFE_UPDATE_PATHS as $safePath) {
            $stubSource = $stubsPath.DIRECTORY_SEPARATOR.$safePath;

            if (str_ends_with($safePath, '/')) {
                // Directory
                if (! $this->files->isDirectory($stubSource)) {
                    continue;
                }

                foreach ($this->files->allFiles($stubSource, true) as $file) {
                    $relativePath = $safePath.str_replace('\\', '/', $file->getRelativePathname());

                    $this->updateSafePath($relativePath, $file->getPathname(), $hashes, $force, $dryRun);
                }

                continue;
            }

            // Single file
            if (! $this->files->exists($stubSource)) {
                continue;
            }

            $this->updateSafePath($safePath, $stubSource, $hashes, $force, $dryRun);
        }
    }

    /**
     * Apply the safe-path decision rule to a single file.
     *
     * Split out so the directory and single-file branches cannot drift apart:
     * the guard is worth nothing if only one of the two paths through the loop
     * consults it.
     *
     * The rule itself lives in {@see ComparesPublishedStubs} — sk:install runs
     * the same one over its publish loop, and a second copy of it here would be
     * a second copy of a data-loss guard.
     *
     * STUB_UP_TO_DATE is folded into the conflict report rather than passing
     * silently: this command's whole purpose is to tell the operator that a
     * package-owned file is out of sync, and a preserved copy is out of sync
     * whether or not the stub itself moved in this release.
     *
     * @param  array<string, string>  $hashes  registry, path => stub hash at install/update time
     */
    private function updateSafePath(string $relativePath, string $stubSource, array $hashes, bool $force, bool $dryRun): void
    {
        $target = base_path($relativePath);
        $targetExists = $this->files->exists($target);

        // md5_file() is false for an unreadable path; '' / null keep that case
        // on the conservative side of the rule instead of raising a TypeError.
        $decision = $this->decidePublishedStub(
            md5_file($stubSource) ?: '',
            $targetExists ? (md5_file($target) ?: null) : null,
            $hashes[$relativePath] ?? null,
            $force,
        );

        switch ($decision) {
            // Already current, or opted out at install time (e.g.
            // --without-ai-skill) — the file on disk is the consumer's business.
            case self::STUB_IDENTICAL:
            case self::STUB_OPTED_OUT:
                return;

                // No usable record: the copy predates hash tracking, or it was
                // re-created after a recorded deletion. Either way we cannot tell
                // a stale stock file from an edited one — so we ask.
            case self::STUB_UNTRACKED:
                $this->untracked[] = $relativePath;

                return;

            case self::STUB_UP_TO_DATE:
            case self::STUB_MODIFIED:
                $this->skipped[] = $relativePath;
                $this->safePathConflicts[] = $relativePath;

                return;
        }

        if (! $dryRun) {
            $this->ensureDirectoryExists(dirname($target));
            $this->files->copy($stubSource, $target);
        }

        $this->updated[] = $relativePath;
    }

    /**
     * Update files that the user may have modified.
     * Only updates if the file hasn't been modified since last install/update.
     */
    private function updateModifiableFiles(bool $force, bool $dryRun): void
    {
        $stubsPath = StarterKitServiceProvider::stubsPath();
        $hashes = $this->loadHashRegistry();

        foreach ($this->files->allFiles($stubsPath, true) as $file) {
            $relativePath = $file->getRelativePathname();
            $targetPath = base_path($relativePath);

            // Skip if it's in safe paths (already handled)
            if ($this->isInSafePaths($relativePath)) {
                continue;
            }

            // Skip files that should never be updated
            if ($this->isNeverUpdate($relativePath)) {
                continue;
            }

            if ($this->isIgnoredStubFile($relativePath)) {
                continue;
            }

            // Skip if target doesn't exist (handled in addNewFiles)
            if (! $this->files->exists($targetPath)) {
                continue;
            }

            // Skip files explicitly opted out at install time (e.g. --without-ai-skill).
            // Even if the target somehow exists, we must not overwrite with package version.
            if (($hashes[$relativePath] ?? null) === '__skipped__') {
                continue;
            }

            // Skip if files are identical
            if ($this->filesAreIdentical($file->getPathname(), $targetPath)) {
                continue;
            }

            // Check if user has modified the file
            $currentHash = md5_file($targetPath);
            $originalHash = $hashes[$relativePath] ?? null;

            if (! $force) {
                if ($originalHash === null) {
                    // No hash record — collect for interactive prompt
                    $this->untracked[] = $relativePath;

                    continue;
                }

                if ($currentHash !== $originalHash) {
                    // User has modified this file — skip it
                    $this->skipped[] = $relativePath;

                    continue;
                }
            }

            if (! $dryRun) {
                $this->ensureDirectoryExists(dirname($targetPath));
                $this->files->copy($file->getPathname(), $targetPath);
            }

            $this->updated[] = $relativePath;
        }
    }

    /**
     * Handle untracked files — no hash record exists.
     * Ask the user which ones to update via multiselect.
     */
    private function resolveUntrackedFiles(bool $dryRun): void
    {
        if (empty($this->untracked)) {
            return;
        }

        if ($dryRun) {
            // In dry-run mode, just report them — no interactive prompt
            return;
        }

        $this->newLine();
        $this->components->warn('The following files have no tracking history and differ from the package version.');
        $this->line('  <fg=gray>This usually happens after a package update that changed these files.</>');
        $this->newLine();

        $options = [];
        foreach ($this->untracked as $path) {
            $options[$path] = $path;
        }

        $toUpdate = multiselect(
            label: 'Which files should be updated? (select only files you did NOT modify)',
            options: $options,
        );

        $stubsPath = StarterKitServiceProvider::stubsPath();

        foreach ($this->untracked as $path) {
            if (in_array($path, $toUpdate)) {
                $stubPath = $stubsPath.DIRECTORY_SEPARATOR.$path;
                $targetPath = base_path($path);
                $this->ensureDirectoryExists(dirname($targetPath));
                $this->files->copy($stubPath, $targetPath);

                $this->updated[] = $path;
            } else {
                $this->skipped[] = $path;
            }
        }
    }

    /**
     * Add new stub files that don't exist in the application yet.
     */
    private function addNewFiles(bool $dryRun): void
    {
        $stubsPath = StarterKitServiceProvider::stubsPath();
        $hashes = $this->loadHashRegistry();

        foreach ($this->files->allFiles($stubsPath, true) as $file) {
            $relativePath = $file->getRelativePathname();
            $targetPath = base_path($relativePath);

            if ($this->isNeverUpdate($relativePath)) {
                continue;
            }

            if ($this->isIgnoredStubFile($relativePath)) {
                continue;
            }

            if ($this->files->exists($targetPath)) {
                continue;
            }

            // Skip if already handled
            if (in_array($relativePath, $this->updated)) {
                continue;
            }

            // If hash registry has an entry, the file was previously handled:
            // installed-then-deleted ('__deleted__'), or explicitly skipped at
            // install time via --without-ai-skill ('__skipped__'). Either way,
            // respect that decision — don't re-add.
            if (isset($hashes[$relativePath])) {
                continue;
            }

            if (! $dryRun) {
                $this->ensureDirectoryExists(dirname($targetPath));
                $this->files->copy($file->getPathname(), $targetPath);
            }

            $this->added[] = $relativePath;
        }
    }

    /**
     * Check if a relative path falls within safe update paths.
     */
    private function isInSafePaths(string $relativePath): bool
    {
        foreach (self::SAFE_UPDATE_PATHS as $safePath) {
            if (str_ends_with($safePath, '/')) {
                if (str_starts_with($relativePath, $safePath)) {
                    return true;
                }
            } else {
                if ($relativePath === $safePath) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check if a file should never be updated (user-customizable files).
     */
    private function isNeverUpdate(string $relativePath): bool
    {
        foreach (self::NEVER_UPDATE_PATHS as $path) {
            if (str_ends_with($path, '/')) {
                if (str_starts_with($relativePath, $path)) {
                    return true;
                }
            } elseif ($relativePath === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * Locally-reproduced artifacts that must never be copied into — or recorded
     * for — a consumer app: dependencies, Vite build output, Wayfinder/unplugin
     * codegen, and OS junk. Composer's export-ignore strips these from the dist
     * tarball, but path / working-copy installs read the stubs directory straight
     * from disk where these may exist. Mirrors InstallCommand::isIgnoredStubFile()
     * so install and update stay in lockstep.
     */
    private function isIgnoredStubFile(string $relativePath): bool
    {
        $normalizedPath = str_replace('\\', '/', $relativePath);

        $ignoredPrefixes = [
            'node_modules/',
            'public/build/',
            'bootstrap/ssr/',
            'resources/js/routes/',
            'vendor/',
        ];

        foreach ($ignoredPrefixes as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return true;
            }
        }

        // Generated type declarations (unplugin auto-import / components resolver),
        // the theme resolver's generated manifest (sk-theme-build.mjs output), and
        // the stub-side npm lockfile (regenerated by install; copying it would pin
        // the consumer to the kit's dependency graph and break `npm ci`).
        if (in_array($normalizedPath, ['auto-imports.d.ts', 'components.d.ts', 'resources/css/theme/_active.css', 'package-lock.json'], true)) {
            return true;
        }

        return basename($normalizedPath) === '.DS_Store';
    }

    /**
     * Check if two files have identical content.
     */
    private function filesAreIdentical(string $source, string $target): bool
    {
        if (! $this->files->exists($target)) {
            return false;
        }

        return md5_file($source) === md5_file($target);
    }

    /**
     * Ensure a directory exists.
     */
    private function ensureDirectoryExists(string $path): void
    {
        if (! $this->files->isDirectory($path)) {
            $this->files->makeDirectory($path, 0755, true);
        }
    }

    /**
     * Whether sk:eject made this directory consumer-owned: any file under it
     * carries the '__ejected__' stamp (the first install ejects User + Role).
     *
     * @param  array<string, string>  $hashes
     */
    private function isEjectedDirectory(string $directory, array $hashes): bool
    {
        foreach ($hashes as $path => $record) {
            if ($record === '__ejected__' && str_starts_with(str_replace('\\', '/', (string) $path), $directory)) {
                return true;
            }
        }

        return false;
    }
}
