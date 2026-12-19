<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Update;

use Lvntr\StarterKit\Console\Commands\UpdateCommand;
use Lvntr\StarterKit\StarterKitServiceProvider;

/**
 * The stub hash registry (hashes.json) that tells kit files from edited ones.
 *
 * Part of {@see UpdateCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait TracksStubHashes
{
    /**
     * Load the hash registry from storage.
     * Automatically migrates old format (target hashes) to new format (stub hashes).
     *
     * @return array<string, string>
     */
    private function loadHashRegistry(): array
    {
        $hashFile = config('starter-kit.published_hashes', storage_path('starter-kit/hashes.json'));

        if (! $this->files->exists($hashFile)) {
            return [];
        }

        $data = json_decode($this->files->get($hashFile), true) ?: [];

        // Already migrated to v2 format (stores stub hashes)
        if (($data['_format'] ?? null) === 'v2') {
            unset($data['_format']);

            return $data;
        }

        // Migrate from old format: old registry stored TARGET hashes which is unreliable.
        // Re-derive by comparing each target against its stub.
        return $this->migrateHashRegistry($data);
    }

    /**
     * Migrate old hash registry (target hashes) to new format (stub hashes).
     *
     * For each stub file:
     * - If target === stub → store stub hash (user hasn't modified)
     * - If target !== stub → don't store (assume user modified, will be skipped)
     *
     * @param  array<string, string>  $oldHashes
     * @return array<string, string>
     */
    private function migrateHashRegistry(array $oldHashes): array
    {
        $stubsPath = StarterKitServiceProvider::stubsPath();
        $newHashes = [];

        foreach ($this->files->allFiles($stubsPath, true) as $file) {
            $relativePath = $file->getRelativePathname();
            $targetPath = base_path($relativePath);

            if ($this->isNeverUpdate($relativePath)) {
                continue;
            }

            if ($this->isIgnoredStubFile($relativePath)) {
                continue;
            }

            if (! $this->files->exists($targetPath)) {
                // File was deleted by user, explicitly skipped at install, or never installed.
                // Preserve the original sentinel so addNewFiles/updateModifiableFiles respect
                // the previous decision (__deleted__ or __skipped__).
                if (isset($oldHashes[$relativePath])) {
                    $sentinel = $oldHashes[$relativePath] === '__skipped__' ? '__skipped__' : '__deleted__';
                    $newHashes[$relativePath] = $sentinel;
                }

                continue;
            }

            $stubHash = md5_file($file->getPathname());
            $targetHash = md5_file($targetPath);

            if ($stubHash === $targetHash) {
                // Target matches current stub — user hasn't modified this file
                $newHashes[$relativePath] = $stubHash;
            } elseif (isset($oldHashes[$relativePath]) && $targetHash === $oldHashes[$relativePath]) {
                // Target matches what was installed (old v1 hash) — user hasn't modified,
                // but the STUB has changed since last install. Store target hash so update
                // will detect it's safe to overwrite.
                $newHashes[$relativePath] = $targetHash;
            }

            // If neither match, user modified the file — don't store → skip (safe).
        }

        // Save migrated registry immediately
        $this->saveHashRegistry($newHashes);

        $this->components->info('Migrated hash registry to v2 format.');

        return $newHashes;
    }

    /**
     * Update the hash registry with STUB hashes for files that were actually updated or added.
     */
    private function updateHashRegistry(): void
    {
        $hashes = $this->loadHashRegistry();
        $stubsPath = StarterKitServiceProvider::stubsPath();

        $changedFiles = array_merge($this->updated, $this->added);

        foreach ($changedFiles as $relativePath) {
            // Skip descriptive entries like "config/filesystems.php (injected DO Spaces disk)"
            if (str_contains($relativePath, ' ')) {
                continue;
            }

            $stubPath = $stubsPath.DIRECTORY_SEPARATOR.$relativePath;
            if ($this->files->exists($stubPath)) {
                // Store the STUB hash, not the target hash
                $hashes[$relativePath] = md5_file($stubPath);
            }
        }

        // Mark stub files that were previously installed but are now missing as deleted.
        // This persists the user's deletion decision so future sk:update / sk:install
        // runs do not restore the file — even after storage/ is cleared or re-deployed.
        foreach ($this->files->allFiles($stubsPath, true) as $file) {
            $relativePath = str_replace('\\', '/', $file->getRelativePathname());

            if ($this->isNeverUpdate($relativePath)) {
                continue;
            }

            if ($this->isIgnoredStubFile($relativePath)) {
                continue;
            }

            $existing = $hashes[$relativePath] ?? null;

            if ($existing === null || $existing === '__deleted__' || $existing === '__skipped__') {
                continue;
            }

            if (! $this->files->exists(base_path($relativePath))) {
                $hashes[$relativePath] = '__deleted__';
            }
        }

        $this->saveHashRegistry($hashes);
    }

    /**
     * Persist the hash registry to disk.
     *
     * @param  array<string, string>  $hashes
     */
    private function saveHashRegistry(array $hashes): void
    {
        $hashFile = config('starter-kit.published_hashes', storage_path('starter-kit/hashes.json'));

        $dir = dirname($hashFile);
        if (! $this->files->isDirectory($dir)) {
            $this->files->makeDirectory($dir, 0755, true);
        }

        $hashes['_format'] = 'v2';

        $this->atomicPut($hashFile, json_encode($hashes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
