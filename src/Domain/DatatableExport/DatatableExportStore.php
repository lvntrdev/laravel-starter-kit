<?php

namespace Lvntr\StarterKit\Domain\DatatableExport;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToRetrieveMetadata;
use RuntimeException;

/**
 * Finished CSV files of queued exports.
 *
 * The path is the ownership record: datatable-exports/{owner}/{key}/{uuid}/{file}.
 * find() only looks below the folder of the user it is given, so another user's
 * export is simply not found.
 */
class DatatableExportStore
{
    private const ROOT = 'datatable-exports';

    /** How long a file can be downloaded. */
    public static function retentionHours(): int
    {
        return max(1, (int) config('starter-kit.datatable.export_retention_hours', 24));
    }

    /** The disk the files live on; web and worker must share it. */
    public function disk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(config('starter-kit.datatable.export_disk', 'local'));

        return $disk;
    }

    /**
     * @param  resource  $stream  a seekable stream; it is read from the start
     * @return string the stored path
     */
    public function put(Authenticatable $user, string $key, string $uuid, $stream): string
    {
        $directory = $this->directory($user, $key, $uuid)
            ?? throw new InvalidArgumentException('Invalid datatable export key or id.');

        $path = "{$directory}/{$key}-".now(resolve_display_timezone($user))->format('Y-m-d_His').'.csv';

        // The writer leaves the pointer at the end; storing from there would
        // produce an empty file.
        rewind($stream);

        // A disk without `throw` reports a failed write by returning false.
        if (! $this->disk()->put($path, $stream, ['visibility' => 'private'])) {
            throw new RuntimeException("Could not store the datatable export [{$path}].");
        }

        return $path;
    }

    /** The path on disk(), or null when the file is missing, expired or not this user's. */
    public function find(Authenticatable $user, string $key, string $uuid): ?string
    {
        $directory = $this->directory($user, $key, $uuid);

        if ($directory === null) {
            return null;
        }

        $files = $this->disk()->files($directory);
        $path = end($files);

        return $path !== false && $this->isExpired($path) === false ? $path : null;
    }

    /** Delete every expired file; returns how many were deleted. */
    public function purgeExpired(): int
    {
        $disk = $this->disk();
        $purged = 0;

        foreach ($disk->allFiles(self::ROOT) as $path) {
            if ($this->isExpired($path) === true && $disk->delete($path)) {
                $purged++;
                $this->removeEmptyParents($disk, $path);
            }
        }

        return $purged;
    }

    /** Null when the file is gone: another purge may run at the same time. */
    private function isExpired(string $path): ?bool
    {
        try {
            return $this->disk()->lastModified($path) < now()->subHours(self::retentionHours())->getTimestamp();
        } catch (UnableToRetrieveMetadata) {
            return null;
        }
    }

    /**
     * rmdir() and not deleteDirectory(): the latter is recursive, so a file
     * another worker stores between an "is it empty" check and the call would
     * be deleted with it. Object stores have no folders to clean up.
     */
    private function removeEmptyParents(FilesystemAdapter $disk, string $path): void
    {
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }

        $directory = dirname($path);

        while (str_starts_with($directory, self::ROOT.'/') && @rmdir($disk->path($directory))) {
            $directory = dirname($directory);
        }
    }

    /** Null for a key or id that must not become a path segment. */
    private function directory(Authenticatable $user, string $key, string $uuid): ?string
    {
        if (! DatatableExportRegistry::isValidKey($key) || ! Str::isUuid($uuid)) {
            return null;
        }

        $owner = sha1($user::class.'|'.$user->getAuthIdentifier());

        return self::ROOT."/{$owner}/{$key}/{$uuid}";
    }
}
