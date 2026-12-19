<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Actions;

use BadMethodCallException;
use Error;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\FileManager\Concerns\ResolvesMediaModel;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Storage\DTOs\PurgeReport;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Throwable;

/**
 * Deletes the source copies left behind by a finished, verified migration —
 * the engine's only destructive step, so it is guarded twice:
 *
 *  - Preconditions: no media row (trashed included) still references the
 *    source, no run is in flight, the latest verify of the target is green
 *    and newer than the latest source → target migrate, and the current
 *    configuration of both disks matches the fingerprint those two runs
 *    recorded (a changed location or access key needs a fresh migrate and
 *    verify first).
 *  - Per object: a source key is deleted only when the target holds the same
 *    key with the same size and the same SHA-256 (both objects are streamed
 *    and hashed). Anything else — including an object that cannot be read —
 *    is kept and reported.
 *
 * Every single deletion runs under the lock StorageMigrationRunner::begin()
 * creates runs under, acquired for that delete alone, and only while no run
 * was created since the preconditions held: a rollback started mid-purge
 * would otherwise move a row back onto a source object that is about to be
 * deleted.
 *
 * Only manifest keys of rows living on the target are touched, one object at
 * a time — never a directory, never a listing, so unrelated objects in the
 * source bucket survive. A dry run deletes nothing (it still reads both
 * copies and writes and removes one probe object, see
 * assertDistinctStorage()).
 */
final class PurgeSourceAction extends BaseAction
{
    use ResolvesMediaModel;

    private const PROBE_PREFIX = '.sk-purge-probe-';

    private const CHUNK = 200;

    /** Held for one delete; outlives a slow remote call, bounds a killed purge. */
    private const LOCK_TTL_SECONDS = 300;

    private const LOCK_WAIT_SECONDS = 10;

    /**
     * @throws StorageMigrationException `purge_precondition` when a guard fails
     */
    public function execute(string $source, string $target, bool $dryRun): PurgeReport
    {
        $latestRunId = $this->assertPreconditions($source, $target);

        $sourceDisk = Storage::disk($source);
        $targetDisk = Storage::disk($target);

        $this->assertDistinctStorage($sourceDisk, $targetDisk);

        $deleted = 0;
        $keptKeys = [];
        $seen = [];

        $rows = $this->mediaQueryWithTrashed()
            ->where(fn (Builder $q) => $q->where('disk', $target)->orWhere('conversions_disk', $target))
            ->lazyById(self::CHUNK);

        foreach ($rows as $media) {
            $redundantKeys = [];

            // A manifest that cannot be built (e.g. a generated conversion the
            // owner no longer registers) propagates: keys that cannot be
            // listed are never deleted, and a rerun skips what is already gone.
            foreach (MediaManifest::for($media) as $entry) {
                $key = $entry['key'];

                if ($entry['disk'] !== $target || $key === '' || str_ends_with($key, '/') || isset($seen[$key]) || isset($redundantKeys[$key])) {
                    continue;
                }

                $redundant = $this->sourceCopyIsRedundant($sourceDisk, $targetDisk, $key);

                if ($redundant === null) {
                    continue;
                }

                // Only keys still on the source afterwards are remembered (so
                // a key shared by two rows counts once); a deleted key reads
                // as absent on second sight, keeping $seen small in a real run.
                if ($redundant && $dryRun) {
                    $seen[$key] = true;
                    $deleted++;

                    continue;
                }

                if ($redundant) {
                    $redundantKeys[$key] = true;

                    continue;
                }

                $seen[$key] = true;
                $keptKeys[] = $key;
            }

            foreach (array_keys($redundantKeys) as $key) {
                $key = (string) $key;

                // One delete per lease: a row with many objects, or slow
                // remote deletes, never outlives the lock while deleting.
                $lock = $this->lockRuns();

                try {
                    // A run created since the preconditions can have moved
                    // rows back onto the source; nothing more is deleted.
                    if ((int) StorageMigrationRun::query()->max('id') !== $latestRunId) {
                        throw StorageMigrationException::purgePrecondition();
                    }

                    $removed = $this->deleteKey($sourceDisk, $key);
                } finally {
                    $lock?->release();
                }

                if ($removed) {
                    $deleted++;

                    continue;
                }

                $seen[$key] = true;
                $keptKeys[] = $key;
            }
        }

        return new PurgeReport($deleted, count($keptKeys), $keptKeys);
    }

    /**
     * Holds StorageMigrationRunner::begin()'s lock so no run is created
     * while source objects are deleted. A store without lock support runs
     * on the run-id check alone (null); a lock that stays taken means a
     * begin() is mid-flight, and the purge stops.
     */
    private function lockRuns(): ?Lock
    {
        try {
            $lock = Cache::lock(StorageMigrationRunner::BEGIN_LOCK_KEY, self::LOCK_TTL_SECONDS);
        } catch (Error|BadMethodCallException) {
            return null;
        }

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw StorageMigrationException::purgePrecondition();
        }

        return $lock;
    }

    /**
     * Cheap database guards, all before any storage I/O. Returns the id of
     * the newest run (0 when none), against which every deletion re-checks.
     *
     * Runs are ordered by id (creation order, monotonic); the finished_at
     * comparison is inclusive because timestamps have one-second resolution
     * and a small migrate + verify can finish within the same second.
     */
    private function assertPreconditions(string $source, string $target): int
    {
        if ($source === $target) {
            throw StorageMigrationException::purgePrecondition();
        }

        // Read first: a run created after this point, even one created
        // between the checks below, differs from the baseline.
        $latestRunId = (int) StorageMigrationRun::query()->max('id');

        // A run in flight can still move rows onto or off the source.
        if (StorageMigrationRun::query()->active()->exists()) {
            throw StorageMigrationException::purgePrecondition();
        }

        $referencesSource = $this->mediaQueryWithTrashed()
            ->where(fn (Builder $q) => $q->where('disk', $source)->orWhere('conversions_disk', $source))
            ->exists();

        if ($referencesSource) {
            throw StorageMigrationException::purgePrecondition();
        }

        $migrate = StorageMigrationRun::query()
            ->where('mode', StorageMigrationRun::MODE_MIGRATE)
            ->where('from_disk', $source)
            ->where('to_disk', $target)
            ->orderByDesc('id')
            ->first();

        // The latest verify regardless of status: an older green verify must
        // not mask a newer red or unfinished one.
        $verify = StorageMigrationRun::query()
            ->where('mode', StorageMigrationRun::MODE_VERIFY)
            ->where('to_disk', $target)
            ->orderByDesc('id')
            ->first();

        $verified = $migrate !== null
            && $migrate->finished_at !== null
            && $verify !== null
            && $verify->status === StorageMigrationRun::STATUS_COMPLETED
            && $verify->finished_at !== null
            && $verify->id > $migrate->id
            && $verify->finished_at->greaterThanOrEqualTo($migrate->finished_at)
            // Both runs checked the disks as configured when they began
            // (StorageMigrationRunner::begin(), same argument order): a disk
            // repointed since then — root, bucket, endpoint, access key —
            // means the verified copies may not be the ones the target
            // serves, or the source may be another location. A run recorded
            // before fingerprints existed proves nothing either.
            && $migrate->disk_fingerprint !== null
            && hash_equals($migrate->disk_fingerprint, StorageDisks::fingerprint($source, $target))
            && $verify->disk_fingerprint !== null
            && hash_equals($verify->disk_fingerprint, StorageDisks::fingerprint($target));

        if (! $verified) {
            throw StorageMigrationException::purgePrecondition();
        }

        return $latestRunId;
    }

    /**
     * Two disk names can point at the same bucket or root. Then every key
     * "verified on the target" is the source object itself, and deleting it
     * would destroy the only copy. A probe written to the source must not be
     * visible on the target; a source that cannot take (and drop) the probe
     * could not be purged anyway.
     */
    private function assertDistinctStorage(FilesystemAdapter $source, FilesystemAdapter $target): void
    {
        $key = self::PROBE_PREFIX.Str::uuid()->toString();

        try {
            $distinct = $source->put($key, 'probe') !== false && ! $target->fileExists($key);
        } catch (Throwable) {
            $distinct = false;
        }

        // Always attempted, so a refused purge leaves no probe behind.
        try {
            $removed = $source->delete($key) !== false;
        } catch (Throwable) {
            $removed = false;
        }

        if (! $distinct || ! $removed) {
            throw StorageMigrationException::purgePrecondition();
        }
    }

    /**
     * null: the source does not hold the key (nothing to delete or keep).
     * true: the target holds the key with the source's size and SHA-256.
     * false: keep — the target copy is missing, differs, or a check failed
     * (size() throws on a missing key; S3 can report an AccessDenied HEAD
     * as existing, which the size read then catches; either object being
     * unreadable keeps the source).
     */
    private function sourceCopyIsRedundant(FilesystemAdapter $source, FilesystemAdapter $target, string $key): ?bool
    {
        try {
            if (! $source->fileExists($key)) {
                return null;
            }

            $size = $source->size($key);

            if (! $target->fileExists($key) || $target->size($key) !== $size) {
                return false;
            }

            $sourceHash = $this->hash($source, $key, $size);

            return $sourceHash !== null && $sourceHash === $this->hash($target, $key, $size);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Streamed SHA-256 of one object, or null when it cannot be read in
     * full (a stream ending before `$size` bytes proves nothing).
     */
    private function hash(FilesystemAdapter $disk, string $key, int $size): ?string
    {
        $stream = $disk->readStream($key);

        if (! is_resource($stream)) {
            return null;
        }

        try {
            $context = hash_init('sha256');

            if (hash_update_stream($context, $stream) !== $size) {
                return null;
            }

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    private function deleteKey(FilesystemAdapter $disk, string $key): bool
    {
        try {
            return $disk->delete($key) !== false;
        } catch (Throwable) {
            return false;
        }
    }
}
