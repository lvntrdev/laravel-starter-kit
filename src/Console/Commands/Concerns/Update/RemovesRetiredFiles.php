<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Update;

use Lvntr\StarterKit\Console\Commands\UpdateCommand;

/**
 * Removing deprecated files and copies that now live in vendor.
 *
 * Part of {@see UpdateCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait RemovesRetiredFiles
{
    /**
     * Remove deprecated files/directories that are no longer part of the package.
     */
    private function removeDeprecatedPaths(bool $dryRun): void
    {
        foreach (self::DEPRECATED_PATHS as $path) {
            $target = base_path($path);

            if (str_ends_with($path, '/')) {
                // Directory — remove only if empty
                if ($this->files->isDirectory($target) && empty($this->files->files($target))) {
                    if (! $dryRun) {
                        $this->files->deleteDirectory($target);
                    }
                    $this->removed[] = $path;
                }
            } else {
                // File
                if ($this->files->exists($target)) {
                    if (! $dryRun) {
                        $this->files->delete($target);
                    }
                    $this->removed[] = $path;
                }
            }
        }
    }

    /**
     * Remove deprecated files that may have been customized by the user.
     *
     * Unlike removeDeprecatedPaths(), these are deleted only when the on-disk
     * content matches a known shipped version (any entry in the path's stock-hash
     * list) OR matches the hash we recorded for it at install/update time. A copy
     * that matches neither is assumed to be user-modified: it is left untouched and
     * reported so the user can migrate their edits manually — no silent data loss.
     *
     * `--force` removes the file regardless of modification, mirroring the override
     * semantics used elsewhere in this command.
     */
    private function removeDeprecatedModifiablePaths(bool $dryRun): void
    {
        $force = (bool) $this->option('force');
        $hashes = $this->loadHashRegistry();
        $registryDirty = false;

        foreach (self::DEPRECATED_MODIFIABLE_PATHS as $path => $stockHashes) {
            $target = base_path($path);

            if (! $this->files->exists($target)) {
                continue;
            }

            $currentHash = md5_file($target);
            $recordedHash = $hashes[$path] ?? null;

            $isUnmodified = $this->deprecatedCopyIsUnmodified($currentHash, $stockHashes, $recordedHash);

            if (! $force && ! $isUnmodified) {
                // User customized the obsolete script — preserve it and warn.
                $this->preservedDeprecated[] = $path;

                continue;
            }

            if (! $dryRun) {
                $this->files->delete($target);

                // Drop any stale registry entry for the removed obsolete path so
                // it does not linger forever. The file no longer ships from stubs,
                // so a '__deleted__' sentinel is unnecessary.
                if (array_key_exists($path, $hashes)) {
                    unset($hashes[$path]);
                    $registryDirty = true;
                }
            }

            $this->removed[] = $path;
        }

        if ($registryDirty && ! $dryRun) {
            $this->saveHashRegistry($hashes);
        }
    }

    /**
     * Decide whether a deprecated, possibly-modified copy is provably unmodified
     * and therefore safe to delete. True when its current hash matches any known
     * shipped (stock) version, or matches the hash recorded for it in the registry.
     * Anything else is treated as user-customized and must be preserved.
     *
     * Pure hash-in / bool-out so the modified-copy safety rule can be unit tested
     * without filesystem access.
     *
     * @param  list<string>  $stockHashes
     */
    private function deprecatedCopyIsUnmodified(string $currentHash, array $stockHashes, ?string $recordedHash): bool
    {
        if (in_array($currentHash, $stockHashes, true)) {
            return true;
        }

        return $recordedHash !== null && $recordedHash === $currentHash;
    }

    /**
     * Migrate the v13.6.0 vendor-first behavior modules: delete the consumer's old
     * published controller/request/Vue copies, but decide removal per MODULE LAYER
     * GROUP — never per individual file. A layer is removed only when EVERY file in
     * it is provably unmodified (its on-disk hash equals the hash recorded for it in
     * the registry). If even one file is preserved (user-modified, untracked, or
     * sentinel-guarded), the ENTIRE layer is preserved.
     *
     * Why group-atomic:
     *   - PHP layer: the vendor controller type-hints its FormRequests by vendor
     *     FQCN. Deleting an unmodified controller while a customized request stays
     *     on disk would route to the vendor controller, which never calls the
     *     consumer's hardened (validation/authorize) request — a one-way alias
     *     bridge (App→vendor) with no vendor→App path. So a single preserved file
     *     pins the whole controller+request group.
     *   - Vue layer: vendor pages import sibling components by relative path; a
     *     partial deletion breaks the consumer build. The tree is all-or-nothing.
     *
     * The php and vue layers of the same module are evaluated INDEPENDENTLY.
     *
     * Vue groups carry an extra precondition: the consumer's resources/js/app.ts
     * must ship the '@lvntr/pages' vendor-fallback resolver. Without it the deleted
     * pages have no resolver and 5 screens fail to build, so when the marker is
     * absent ALL Vue groups are preserved and an actionable warning is printed. The
     * PHP layer is never affected by app.ts (its alias bridge is server-side).
     *
     * A removed file's registry entry becomes a '__deleted__' sentinel so a later
     * sk:install / sk:update never restores it (these no longer ship from stubs, so
     * the sentinel keeps the deletion durable across a cleared storage/). A
     * preserved file is reported so the user keeps WINNING — the controller/request
     * via the file_exists-guarded alias (backwardCompatAliasPlan), the Vue page via
     * the app.ts vendor fallback. `--force` removes regardless of modification,
     * mirroring the override semantics used elsewhere; it does NOT bypass the
     * '__ejected__' guard or the app.ts Vue precondition.
     */
    private function removeVendorMigratedPaths(bool $dryRun): void
    {
        $force = (bool) $this->option('force');
        $hashes = $this->loadHashRegistry();
        $registryDirty = false;

        $appTsHasVendorFallback = $this->appTsShipsVendorPageFallback();

        foreach (self::VENDOR_MIGRATED_MODULES as $layers) {
            foreach (['php', 'vue'] as $layer) {
                $entries = $layers[$layer] ?? [];

                if ($entries === []) {
                    continue;
                }

                // Vue pages resolve only via the app.ts vendor fallback. Without
                // that resolver, deleting them would break the build — preserve the
                // whole group (and let the one-time warning below explain why).
                if ($layer === 'vue' && ! $appTsHasVendorFallback) {
                    foreach ($this->vendorMigratedLayerFiles($entries) as $relativePath) {
                        $this->preservedDeprecated[] = $relativePath;
                    }

                    continue;
                }

                $registryDirty = $this->processVendorMigratedLayer(
                    $entries,
                    $hashes,
                    $force,
                    $dryRun,
                ) || $registryDirty;
            }
        }

        if ($registryDirty && ! $dryRun) {
            $this->saveHashRegistry($hashes);
        }

        if (! $appTsHasVendorFallback && $this->vendorMigratedModulesHaveVuePages()) {
            $this->warnAppTsVendorFallbackMissing();
        }
    }

    /**
     * Evaluate a single module layer (php or vue) as one atomic unit. Removal is
     * all-or-nothing: the layer is deleted only if EVERY file in it is removable
     * (unmodified vs. its registry record, or --force). If any file is preserved
     * the whole layer is preserved. Sentinel-recorded files ('__deleted__' /
     * '__skipped__' / '__ejected__') are treated as already-resolved: they neither
     * block the group nor get re-stamped — the prior decision stands.
     *
     * Returns whether the hash registry was mutated (so the caller can persist it).
     *
     * @param  list<string>  $entries  the layer's path entries (dirs and/or files)
     * @param  array<string, string>  $hashes  by-reference registry
     */
    private function processVendorMigratedLayer(array $entries, array &$hashes, bool $force, bool $dryRun): bool
    {
        $present = [];   // [relativePath => currentHash] for files we may delete
        $blocked = false;

        foreach ($this->vendorMigratedLayerFiles($entries) as $relativePath) {
            $target = base_path($relativePath);

            if (! $this->files->exists($target)) {
                continue;
            }

            $recordedHash = $hashes[$relativePath] ?? null;

            // Sentinels are already-resolved decisions: skip without touching and
            // without letting them block the rest of the group. The '__ejected__'
            // guard sits BEFORE the --force path on purpose — this sweep removes
            // OLD published copies, never the user's own ejected module, so even
            // --force must leave an ejected copy alone (the consumer revokes it by
            // deleting the file, not via sk:update).
            if ($recordedHash === '__deleted__' || $recordedHash === '__skipped__' || $recordedHash === '__ejected__') {
                continue;
            }

            $currentHash = md5_file($target);

            if (! $this->vendorMigratedCopyIsRemovable($currentHash, $recordedHash, $force)) {
                // No record (untracked) or content differs → user-customized. One
                // preserved file pins the WHOLE group (atomicity).
                $blocked = true;

                continue;
            }

            $present[$relativePath] = $currentHash;
        }

        if ($blocked) {
            // Atomic preserve: report every still-present file in the group so the
            // user sees the complete set their edit is keeping consumer-owned.
            foreach ($this->vendorMigratedLayerFiles($entries) as $relativePath) {
                if ($this->files->exists(base_path($relativePath))) {
                    $this->preservedDeprecated[] = $relativePath;
                }
            }

            return false;
        }

        if ($present === []) {
            return false;
        }

        $registryDirty = false;

        foreach ($present as $relativePath => $_currentHash) {
            $target = base_path($relativePath);

            if (! $dryRun) {
                $this->files->delete($target);
                $this->pruneEmptyAncestors(dirname($target));

                // Persist the deletion so install/update never restore it.
                $hashes[$relativePath] = '__deleted__';
                $registryDirty = true;
            }

            $this->removed[] = $relativePath;
        }

        return $registryDirty;
    }

    /**
     * Expand a layer's path entries into the concrete relative file paths they
     * cover (directories walked recursively, bare files passed through).
     *
     * @param  list<string>  $entries
     * @return list<string>
     */
    private function vendorMigratedLayerFiles(array $entries): array
    {
        $files = [];

        foreach ($entries as $entry) {
            foreach ($this->vendorMigratedRelativeFiles($entry) as $relativePath) {
                $files[] = $relativePath;
            }
        }

        return $files;
    }

    /**
     * Whether the consumer's resources/js/app.ts ships the vendor page fallback
     * resolver ('@lvntr/pages' glob). True when the marker is present. When app.ts
     * is absent we return false (no resolver guarantee → preserve Vue, warn).
     */
    private function appTsShipsVendorPageFallback(): bool
    {
        $appTs = base_path('resources/js/app.ts');

        if (! $this->files->exists($appTs)) {
            return false;
        }

        return str_contains($this->files->get($appTs), self::APP_TS_VENDOR_PAGE_MARKER);
    }

    /**
     * Whether any vendor-migrated module still has Vue page files on disk. Used to
     * suppress the app.ts warning when there is nothing to migrate anyway.
     */
    private function vendorMigratedModulesHaveVuePages(): bool
    {
        foreach (self::VENDOR_MIGRATED_MODULES as $layers) {
            foreach ($this->vendorMigratedLayerFiles($layers['vue'] ?? []) as $relativePath) {
                if ($this->files->exists(base_path($relativePath))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Warn that Vue groups were preserved because app.ts lacks the vendor page
     * fallback, with the concrete remediation steps.
     */
    private function warnAppTsVendorFallbackMissing(): void
    {
        $this->newLine();
        $this->components->warn('resources/js/app.ts has no vendor page fallback — the 5 behavior-module Vue trees were left in place.');
        $this->line('  <fg=gray>The migrated pages resolve through the \'@lvntr/pages\' fallback in app.ts, which your</>');
        $this->line('  <fg=gray>copy does not ship yet. Deleting them now would leave the screens unresolvable at build.</>');
        $this->line('  <fg=gray>Update app.ts first (sk:update can refresh it if your copy is unmodified), then re-run</>');
        $this->line('  <fg=gray>sk:update to migrate the Vue trees. Controllers/requests were unaffected (server-side alias).</>');
        $this->newLine();
    }

    /**
     * Decide whether a vendor-migrated app copy may be safely deleted. Unlike the
     * theme-script rule there is NO stock-hash list — the only safe unmodified signal
     * is an exact match against the hash recorded for the file at install/update time.
     * A file with no record (untracked) or one whose content differs from its record
     * is treated as user-customized and preserved. `--force` removes it regardless.
     *
     * Pure hash-in / bool-out so the destructive decision can be unit tested without
     * filesystem access (mirrors deprecatedCopyIsUnmodified). Sentinel records
     * ('__deleted__'/'__skipped__') are filtered by the caller before this is reached.
     */
    private function vendorMigratedCopyIsRemovable(string $currentHash, ?string $recordedHash, bool $force): bool
    {
        if ($force) {
            return true;
        }

        return $recordedHash !== null && $recordedHash === $currentHash;
    }

    /**
     * Expand a VENDOR_MIGRATED_PATHS entry into the concrete relative file paths it
     * covers. A directory entry (trailing "/") yields every file under it (only
     * those that still exist on disk); a bare file yields itself.
     *
     * @return list<string>
     */
    private function vendorMigratedRelativeFiles(string $path): array
    {
        if (! str_ends_with($path, '/')) {
            return [$path];
        }

        $dir = base_path($path);

        if (! $this->files->isDirectory($dir)) {
            return [];
        }

        $files = [];
        foreach ($this->files->allFiles($dir, true) as $file) {
            $files[] = $path.str_replace('\\', '/', $file->getRelativePathname());
        }

        return $files;
    }

    /**
     * Remove now-empty directories left behind after deleting a migrated file,
     * walking up toward base_path() but never deleting base_path() itself or any
     * directory that still has contents. Keeps the consumer tree tidy after the
     * controller/request/Vue copies are migrated to vendor.
     */
    private function pruneEmptyAncestors(string $dir): void
    {
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR);

        while (true) {
            $normalized = rtrim($dir, DIRECTORY_SEPARATOR);

            if ($normalized === $base || $normalized === '' || ! str_starts_with($normalized, $base.DIRECTORY_SEPARATOR)) {
                return;
            }

            if (! $this->files->isDirectory($dir)) {
                return;
            }

            // Stop at the first non-empty directory (files OR subdirectories).
            if ($this->files->files($dir) !== [] || $this->files->directories($dir) !== []) {
                return;
            }

            $this->files->deleteDirectory($dir);
            $dir = dirname($dir);
        }
    }
}
