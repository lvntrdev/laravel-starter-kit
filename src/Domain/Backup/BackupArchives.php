<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup;

use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use Lvntr\StarterKit\Support\PersonalDataMasker;
use Throwable;

/**
 * The archives spatie/laravel-backup wrote: `{backup.name}/*.zip` on each
 * `backup.backup.destination.disks` disk.
 *
 * Read through the Storage layer and the package's config, never through its
 * classes: the kit does not require the package.
 */
class BackupArchives
{
    private const PROVIDER = 'Spatie\Backup\BackupServiceProvider';

    /** An archive that is not shown can still be found by its id. */
    private const LIMIT = 200;

    private const MESSAGE_LENGTH = 500;

    /** Spatie's provider is autoloadable AND its config is loaded. */
    public function installed(): bool
    {
        return class_exists(self::PROVIDER) && filled(config('backup.backup.name'));
    }

    /** @return list<string> */
    public function disks(): array
    {
        return array_values(array_unique(array_map('strval', (array) config('backup.backup.destination.disks', []))));
    }

    /**
     * @return list<BackupArchive>
     *
     * @throws Throwable when the disk cannot be listed
     */
    public function onDisk(string $disk): array
    {
        $storage = Storage::disk($disk);
        $archives = [];

        // Lazy: a disk that cannot be reached throws inside the loop.
        foreach ($storage->listContents((string) config('backup.backup.name'), true) as $file) {
            if (! $file instanceof FileAttributes || strtolower(pathinfo($file->path(), PATHINFO_EXTENSION)) !== 'zip') {
                continue;
            }

            // Some adapters (FTP) leave these out of the listing.
            $archives[] = new BackupArchive(
                $disk,
                $file->path(),
                $file->fileSize() ?? $storage->size($file->path()),
                $file->lastModified() ?? $storage->lastModified($file->path()),
            );
        }

        return $archives;
    }

    /**
     * The newest archives of all disks. A disk that cannot be listed gives an
     * error entry and the others still show.
     *
     * @return array{archives: list<BackupArchive>, errors: list<array{disk: string, message: string}>}
     */
    public function newest(): array
    {
        $archives = $errors = [];

        foreach ($this->installed() ? $this->disks() : [] as $disk) {
            try {
                array_push($archives, ...$this->onDisk($disk));
            } catch (Throwable $e) {
                $errors[] = ['disk' => $disk, 'message' => self::errorText($e)];
            }
        }

        usort($archives, static fn (BackupArchive $a, BackupArchive $b): int => [$b->timestamp, $b->path] <=> [$a->timestamp, $a->path]);

        return ['archives' => array_slice($archives, 0, self::LIMIT), 'errors' => $errors];
    }

    /** Looks the id up in the server's own listing; nothing the client sends reaches a disk. */
    public function find(string $id): ?BackupArchive
    {
        foreach ($this->installed() ? $this->disks() : [] as $disk) {
            try {
                $archives = $this->onDisk($disk);
            } catch (Throwable) {
                // The index already names this disk; the archive may be on the next one.
                continue;
            }

            foreach ($archives as $archive) {
                if (hash_equals($archive->id(), $id)) {
                    return $archive;
                }
            }
        }

        return null;
    }

    /** The message of an exception, fit for the panel. */
    public static function errorText(Throwable $e): string
    {
        // Masked before it is cut: half an email address is no longer recognised.
        $text = trim(PersonalDataMasker::maskText(mb_scrub($e->getMessage(), 'UTF-8')));

        return mb_substr($text !== '' ? $text : $e::class, 0, self::MESSAGE_LENGTH);
    }
}
