<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\FileManager\Concerns\ResolvesMediaModel;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Throwable;

/**
 * Refuses a migration that cannot succeed or would be unsafe, before any
 * row is touched. Config-only checks run first; I/O checks never modify the
 * source and leave nothing behind on the target.
 */
final class StorageMigrationPreflight extends BaseAction
{
    use ResolvesMediaModel;

    /** Source rows sampled for the readability check. */
    private const SOURCE_SAMPLE = 5;

    private const PROBE_PREFIX = '.sk-storage-probe-';

    /**
     * @throws StorageMigrationException
     */
    public static function check(string $from, string $to): void
    {
        if ($from === $to) {
            throw StorageMigrationException::sameDisk();
        }

        $disks = config('filesystems.disks');
        $disks = is_array($disks) ? $disks : [];
        $resolved = [];

        foreach ([$from, $to] as $disk) {
            // A scoped disk whose parent chain is broken has no visibility
            // that could be checked: refused like a missing disk.
            if (! Arr::exists($disks, $disk) || ! is_array($disks[$disk]) || ($resolved[$disk] = StorageDisks::resolvedConfig($disk)) === null) {
                throw StorageMigrationException::unknownDisk();
            }
        }

        // A non-public source moved onto a public disk would publish every
        // file (cf. FileItemDTO::publicUrl: a public disk serves its bytes
        // to anyone with the path). Effective visibility: a scoped disk
        // writes with its parent's unless it overrides it.
        if (($resolved[$from]['visibility'] ?? null) !== 'public' && ($resolved[$to]['visibility'] ?? null) === 'public') {
            throw StorageMigrationException::visibilityMismatch();
        }

        (new self)->assertSourceReadable($from);

        self::probeTarget($to);
    }

    /**
     * Reads the original of up to SOURCE_SAMPLE source rows; one readable
     * object proves read access with GetObject alone (exists() proves
     * nothing: S3 reports an AccessDenied HEAD as "exists"). When every
     * sample fails, a shallow listing of the disk root separates orphaned
     * rows on a healthy disk (left to the per-row `missing_source` outcome)
     * from a disk that cannot be reached at all. No rows on the source means
     * there is nothing to read and nothing to refuse.
     */
    private function assertSourceReadable(string $from): void
    {
        $samples = $this->mediaQueryWithTrashed()
            ->where('disk', $from)
            ->orderBy('id')
            ->limit(self::SOURCE_SAMPLE)
            ->get();

        if ($samples->isEmpty()) {
            return;
        }

        $last = null;

        foreach ($samples as $media) {
            try {
                $stream = Storage::disk($from)->readStream($media->getPathRelativeToRoot());

                if (is_resource($stream)) {
                    fclose($stream);

                    return;
                }
            } catch (Throwable $e) {
                $last = $e;
            }
        }

        try {
            foreach (Storage::disk($from)->getDriver()->listContents('', false) as $entry) {
                break;
            }

            return;
        } catch (Throwable $e) {
            $last = $e;
        }

        throw StorageMigrationException::sourceUnreadable($last);
    }

    /**
     * Writes a random probe object, reads it back byte-for-byte and deletes
     * it. Return values are checked as well as exceptions: a disk without
     * `throw => true` reports failures as false/null.
     */
    private static function probeTarget(string $to): void
    {
        // Resolving the disk builds its adapter, which throws on an
        // incomplete config (unsupported driver, S3 client options): that
        // is a target refusal, not an unhandled error.
        try {
            $disk = Storage::disk($to);
        } catch (Throwable $e) {
            throw StorageMigrationException::targetProbeFailed($e);
        }

        $key = self::PROBE_PREFIX.Str::uuid()->toString();
        $payload = Str::random(40);
        $failure = null;

        try {
            $roundTrip = $disk->put($key, $payload) !== false && $disk->get($key) === $payload;
        } catch (Throwable $e) {
            $roundTrip = false;
            $failure = $e;
        }

        // Always attempted, so a failed round trip leaves no probe behind.
        try {
            $deleted = $disk->delete($key) !== false;
        } catch (Throwable $e) {
            $deleted = false;
            $failure ??= $e;
        }

        if (! $roundTrip || ! $deleted) {
            throw StorageMigrationException::targetProbeFailed($failure);
        }
    }
}
