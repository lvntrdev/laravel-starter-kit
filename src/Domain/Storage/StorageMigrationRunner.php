<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage;

use BadMethodCallException;
use Error;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lvntr\StarterKit\Domain\FileManager\Concerns\ResolvesMediaModel;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\Storage\Actions\MigrateMediaAction;
use Lvntr\StarterKit\Domain\Storage\Actions\StorageMigrationPreflight;
use Lvntr\StarterKit\Domain\Storage\Actions\VerifyMediaAction;
use Lvntr\StarterKit\Domain\Storage\DTOs\MediaMigrationOutcome;
use Lvntr\StarterKit\Domain\Storage\Enums\MediaMigrationStatus;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use Lvntr\StarterKit\Domain\Storage\Support\RcloneTransfer;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Drives a migrate or verify run over the whole media table, chunk by chunk,
 * resumable from `cursor_media_id`.
 *
 * One run is active at a time (status pending/running is the lock). The
 * unit of progress is a media row: its outcome, the counters and the cursor
 * are committed together after every row, under a row lock on the run, so a
 * second driver of the same run (the CLI resuming while a queued job is
 * still alive) never counts a row twice; a per-run cache lock lets only one
 * of them copy a row at a time. Soft-deleted media rows are included: their
 * files are still on the disk.
 */
final class StorageMigrationRunner
{
    use ResolvesMediaModel;

    /** Problem rows kept in `report`; the counters stay exact beyond it. */
    public const REPORT_LIMIT = 500;

    private const PAGE_SIZE = 100;

    private const MESSAGE_LIMIT = 500;

    /** Original bytes per rclone batch (conversions come on top). */
    private const BATCH_BYTES = 250 * 1024 * 1024;

    private const BATCH_ROWS = 200;

    /** Shared with PurgeSourceAction: no run is created while it is held. */
    public const BEGIN_LOCK_KEY = 'sk:storage-migration:begin';

    /** Serialises the drivers of one run (CLI + queue worker). */
    private const ROW_LOCK_KEY = 'sk:storage-migration:run:';

    /** Outlives one row's copy; bounds a lock left by a killed driver. */
    private const ROW_LOCK_TTL_SECONDS = 600;

    private const ROW_LOCK_WAIT_SECONDS = 10;

    private const BEGIN_LOCK_TTL_SECONDS = 60;

    private const BEGIN_LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly MigrateMediaAction $migrate,
        private readonly VerifyMediaAction $verify,
        private readonly SettingService $settings,
        private readonly RcloneTransfer $rclone,
    ) {}

    /**
     * Returns the active run when it is the same mode + from + to (resume);
     * refuses with `already_running` when a different run is active.
     * Otherwise creates a pending run. A new migrate run passes Preflight
     * first, then points `storage.media_disk` at `$to` (kit disks only) so
     * new uploads land on the target while the run copies the rest.
     *
     * @throws StorageMigrationException
     */
    public function begin(string $mode, ?string $from, string $to, ?string $userId): StorageMigrationRun
    {
        if ($mode === StorageMigrationRun::MODE_VERIFY) {
            $from = null;
        } elseif ($mode !== StorageMigrationRun::MODE_MIGRATE || $from === null) {
            throw new InvalidArgumentException('A storage migration run needs mode "migrate" with a source disk, or mode "verify".');
        }

        $active = $this->resumable($mode, $from, $to);

        if ($active !== null) {
            return $active;
        }

        if ($from !== null) {
            StorageMigrationPreflight::check($from, $to);
        } else {
            $this->assertDiskExists($to);
        }

        // The status lock has no database constraint behind it: two requests
        // passing the check above at once would both create a run.
        $lock = $this->beginLock();

        try {
            $active = $this->resumable($mode, $from, $to);

            if ($active !== null) {
                return $active;
            }

            $flip = $from !== null && in_array($to, StorageDisks::KIT, true);

            $run = StorageMigrationRun::query()->getConnection()->transaction(function () use ($mode, $from, $to, $userId, $flip): StorageMigrationRun {
                $run = StorageMigrationRun::query()->create([
                    'mode' => $mode,
                    'from_disk' => $from,
                    'to_disk' => $to,
                    'disk_fingerprint' => StorageDisks::fingerprint(...array_filter([$from, $to], 'is_string')),
                    'status' => StorageMigrationRun::STATUS_PENDING,
                    'total' => $this->mediaOn($from ?? $to)->count(),
                    'started_by_user_id' => $userId,
                ]);

                if ($flip) {
                    $this->settings->setValue('storage.media_disk', $to);
                }

                return $run;
            });

            if ($flip) {
                config(['media-library.disk_name' => $to]);
            }

            return $run;
        } finally {
            $lock?->release();
        }
    }

    /**
     * Disks media rows can still be served from because of the latest
     * migrate run, for the CSP: `media_disk` already names the target when
     * the run begins, while unmigrated (or failed) rows keep using the
     * source until a clean completion leaves none there. Never throws — it
     * runs on every response, also before the table is migrated — hence the
     * cache, which StorageMigrationRun drops on every save.
     *
     * @return list<string>
     */
    public static function transitionDisks(): array
    {
        try {
            return Cache::remember(
                StorageMigrationRun::TRANSITION_CACHE_KEY,
                60,
                static fn (): array => self::queryTransitionDisks(),
            );
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private static function queryTransitionDisks(): array
    {
        $run = StorageMigrationRun::query()
            ->where('mode', StorageMigrationRun::MODE_MIGRATE)
            ->latest('id')
            ->first(['from_disk', 'to_disk', 'status']);

        if ($run === null) {
            return [];
        }

        $disks = [$run->to_disk];

        if ($run->status !== StorageMigrationRun::STATUS_COMPLETED && is_string($run->from_disk)) {
            $disks[] = $run->from_disk;
        }

        return $disks;
    }

    /**
     * Processes up to `$limit` rows (all remaining when null) after the
     * cursor. Returns true once the run is finished — including a run that
     * was already completed or failed, which is left untouched. Returns
     * false without progress while another driver of the run holds a row.
     *
     * `$seconds` is the time a queue job can spend here: no new batch starts
     * after a quarter of it, and rclone and the batch stop when it runs out.
     */
    public function runChunk(StorageMigrationRun $run, ?int $limit = null, ?int $seconds = null): bool
    {
        $run->refresh();

        if (! $this->isActive($run)) {
            return true;
        }

        if (! $this->disksUnchanged($run)) {
            return true;
        }

        if ($run->status === StorageMigrationRun::STATUS_PENDING) {
            $run->newQuery()
                ->whereKey($run->getKey())
                ->where('status', StorageMigrationRun::STATUS_PENDING)
                ->update(['status' => StorageMigrationRun::STATUS_RUNNING, 'started_at' => now()]);

            $run->refresh();
        }

        $limit = $limit === null ? null : max(1, $limit);
        $media = $this->remaining($run)->lazyById(min($limit ?? self::PAGE_SIZE, self::PAGE_SIZE));

        if ($limit !== null) {
            $media = $media->take($limit);
        }

        $started = microtime(true);
        $first = true;

        $bulk = $run->mode === StorageMigrationRun::MODE_MIGRATE
            && RcloneTransfer::supports((string) $run->from_disk, $run->to_disk);

        foreach ($this->batches($media, $bulk) as $batch) {
            $elapsed = microtime(true) - $started;

            // Stop early enough that the next batch still fits; the first
            // one always runs, so every call makes progress.
            if (! $first && $seconds !== null && $elapsed > $seconds / 4) {
                return false;
            }

            $first = false;

            // One driver at a time copies: the other waits here and then
            // finds the cursor moved on.
            $proven = [];

            if ($bulk) {
                try {
                    $lock = $this->rowLock($run);
                } catch (LockTimeoutException) {
                    return false;
                }

                try {
                    $run->refresh();

                    if (! $this->isActive($run)) {
                        return true;
                    }

                    $proven = $this->transfer(
                        $run,
                        array_filter($batch, fn (Media $row): bool => ! $this->isRecorded($run, $row)),
                        $seconds === null ? null : $seconds - $elapsed,
                    );
                } finally {
                    $lock?->release();
                }
            }

            foreach ($batch as $index => $row) {
                // Rows rclone left to the built-in copy are slow.
                if ($index > 0 && $seconds !== null && microtime(true) - $started > $seconds) {
                    return false;
                }

                // Another driver of this run has already recorded this row. It
                // may also have moved a row onto a key proven here, so from
                // now on every proof has its owner checked.
                if ($this->isRecorded($run, $row)) {
                    $proven = array_fill_keys(array_keys($proven), true);

                    continue;
                }

                // Taken per row, so its lease never has to outlast more than
                // one copy. Two drivers copying the same row race on the
                // target object, and the one losing the flip would record
                // `changed_concurrently` over the winner's `migrated`.
                try {
                    $lock = $this->rowLock($run);
                } catch (LockTimeoutException) {
                    return false;
                }

                try {
                    $run->refresh();

                    if (! $this->isActive($run)) {
                        return true;
                    }

                    if ($this->isRecorded($run, $row)) {
                        $proven = array_fill_keys(array_keys($proven), true);

                        continue;
                    }

                    $this->record($run, $this->process($run, $row, $proven));
                } finally {
                    $lock?->release();
                }

                if (! $this->isActive($run)) {
                    return true;
                }
            }
        }

        if ($this->remaining($run)->exists()) {
            return false;
        }

        $this->finish($run);

        return true;
    }

    /**
     * A queue worker keeps the disk config it booted with: after the
     * target's bucket or endpoint is changed in Settings it would copy to
     * the old location while the flipped rows resolve to the new one.
     * Such a run is failed instead of continued.
     */
    private function disksUnchanged(StorageMigrationRun $run): bool
    {
        if ($run->disk_fingerprint === null) {
            return true;
        }

        $current = StorageDisks::fingerprint(...array_filter([$run->from_disk, $run->to_disk], 'is_string'));

        if (hash_equals($run->disk_fingerprint, $current)) {
            return true;
        }

        $run->newQuery()
            ->whereKey($run->getKey())
            ->active()
            ->update([
                'status' => StorageMigrationRun::STATUS_FAILED,
                'error' => 'The configuration of the run\'s disks changed after it started (or this worker booted before the change). Restart the queue workers and start the migration again.',
                'finished_at' => now(),
            ]);

        $run->refresh();

        return false;
    }

    /**
     * Rows handled together: a single row for the built-in copy; with
     * rclone, as many as it should transfer in parallel, capped in bytes so
     * a batch of large files still fits a queue job. A larger file goes alone.
     *
     * @param  iterable<Media>  $media
     * @return iterable<list<Media>>
     */
    private function batches(iterable $media, bool $bulk): iterable
    {
        $batch = [];
        $bytes = 0;

        foreach ($media as $row) {
            $size = (int) $row->size;

            if ($batch !== [] && (! $bulk || count($batch) >= self::BATCH_ROWS || $bytes + $size > self::BATCH_BYTES)) {
                yield $batch;
                $batch = [];
                $bytes = 0;
            }

            $batch[] = $row;
            $bytes += $size;
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    private function isRecorded(StorageMigrationRun $run, Media $row): bool
    {
        return $run->cursor_media_id !== null && (int) $row->getKey() <= $run->cursor_media_id;
    }

    /**
     * Copies the batch's objects with rclone and returns the proven keys. An
     * original whose size is not `media.size` is not copied, so a broken
     * file never reaches the target, and neither is a key two rows of the
     * batch share, since a proof belongs to one row; MigrateMediaAction
     * handles both.
     *
     * @param  array<int, Media>  $batch
     * @return array<string, bool>
     */
    private function transfer(StorageMigrationRun $run, array $batch, ?float $seconds): array
    {
        $objects = [];
        $shared = [];

        foreach ($batch as $row) {
            try {
                $manifest = MediaManifest::for($row);
            } catch (Throwable) {
                continue;
            }

            $mine = [];

            foreach ($manifest as $entry) {
                if ($entry['disk'] === $run->from_disk) {
                    $mine[$entry['key']] = $entry['role'] === 'original' ? (int) $row->size : null;
                }
            }

            $shared += array_intersect_key($mine, $objects);
            $objects += $mine;
        }

        $objects = array_diff_key($objects, $shared);

        return $this->rclone->copy((string) $run->from_disk, $run->to_disk, $objects, $seconds);
    }

    /**
     * @param  array<string, bool>  $proven
     */
    private function process(StorageMigrationRun $run, Media $media, array $proven): MediaMigrationOutcome
    {
        // The actions report I/O problems as outcomes; this catch only keeps
        // an unexpected throw from aborting the chunk and replaying the row.
        try {
            return $run->mode === StorageMigrationRun::MODE_VERIFY
                ? $this->verify->execute($media, $run->to_disk)
                : $this->migrate->execute($media, (string) $run->from_disk, $run->to_disk, $proven);
        } catch (Throwable $e) {
            return new MediaMigrationOutcome((int) $media->getKey(), MediaMigrationStatus::Failed, null, $e->getMessage());
        }
    }

    /**
     * Advances the cursor past the row and counts its outcome in one locked
     * write. Dropped when the run stopped being active or the row is already
     * behind the cursor (recorded by another driver).
     */
    private function record(StorageMigrationRun $run, MediaMigrationOutcome $outcome): void
    {
        $run->getConnection()->transaction(function () use ($run, $outcome): void {
            $this->lockAndSync($run);

            if (! $this->isActive($run) || ($run->cursor_media_id !== null && $outcome->mediaId <= $run->cursor_media_id)) {
                return;
            }

            $run->cursor_media_id = $outcome->mediaId;
            $run->processed++;

            match ($outcome->status) {
                MediaMigrationStatus::Migrated, MediaMigrationStatus::Verified => $run->migrated++,
                MediaMigrationStatus::Skipped => $run->skipped++,
                MediaMigrationStatus::MissingSource => $run->missing++,
                MediaMigrationStatus::Mismatch => $run->mismatched++,
                MediaMigrationStatus::ChangedConcurrently, MediaMigrationStatus::Failed => $run->failed++,
            };

            $report = $run->report ?? [];

            if ($this->isProblem($outcome->status) && count($report) < self::REPORT_LIMIT) {
                $report[] = [
                    'media_id' => $outcome->mediaId,
                    'status' => $outcome->status->value,
                    'key' => $outcome->key,
                    'message' => $outcome->message === null ? null : Str::limit($outcome->message, self::MESSAGE_LIMIT),
                ];
                $run->report = $report;
            }

            $run->save();
        });
    }

    private function finish(StorageMigrationRun $run): void
    {
        $run->getConnection()->transaction(function () use ($run): void {
            $this->lockAndSync($run);

            if (! $this->isActive($run)) {
                return;
            }

            $remaining = $run->mode === StorageMigrationRun::MODE_MIGRATE
                ? $this->mediaOn((string) $run->from_disk)->count()
                : 0;

            $clean = $run->missing + $run->mismatched + $run->failed === 0 && $remaining === 0;

            $run->remaining_on_source = $remaining;
            $run->finished_at = now();
            $run->status = $clean ? StorageMigrationRun::STATUS_COMPLETED : StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS;
            $run->save();
        });
    }

    /**
     * Re-reads the run under a row lock (MySQL/MariaDB; SQLite serialises
     * writers) and makes it the in-memory state, so the next save writes a
     * delta on top of what other drivers committed.
     */
    private function lockAndSync(StorageMigrationRun $run): void
    {
        $fresh = $run->newQuery()->lockForUpdate()->findOrFail($run->getKey());

        $run->setRawAttributes($fresh->getAttributes(), true);
    }

    /**
     * Rows a run still has to visit: those referencing the scanned disk
     * after the cursor, in id order.
     *
     * @return Builder<Media>
     */
    private function remaining(StorageMigrationRun $run): Builder
    {
        $disk = $run->mode === StorageMigrationRun::MODE_MIGRATE ? (string) $run->from_disk : $run->to_disk;

        return $this->mediaOn($disk)->where('id', '>', $run->cursor_media_id ?? 0);
    }

    /**
     * Media rows (trashed included) that keep any object on `$disk`. The OR
     * is grouped so it never escapes the cursor condition.
     *
     * @return Builder<Media>
     */
    private function mediaOn(string $disk): Builder
    {
        return $this->mediaQueryWithTrashed()
            ->where(fn (Builder $query) => $query->where('disk', $disk)->orWhere('conversions_disk', $disk));
    }

    /**
     * @throws StorageMigrationException when a different run is active
     */
    private function resumable(string $mode, ?string $from, string $to): ?StorageMigrationRun
    {
        $active = StorageMigrationRun::query()->active()->orderBy('id')->first();

        if ($active === null) {
            return null;
        }

        if ($active->mode === $mode && $active->from_disk === $from && $active->to_disk === $to) {
            return $active;
        }

        throw StorageMigrationException::alreadyRunning();
    }

    /**
     * Verify skips Preflight, but a disk name that is not configured would
     * match no media row and "verify" green; refuse it like Preflight does.
     */
    private function assertDiskExists(string $disk): void
    {
        $disks = config('filesystems.disks');

        if (! is_array($disks) || ! Arr::exists($disks, $disk) || ! is_array($disks[$disk])) {
            throw StorageMigrationException::unknownDisk();
        }
    }

    /**
     * Same posture as PurgeFileManagerTrashCommand::acquireLock(): a store
     * without lock support runs unprotected (null); a lock that stays taken
     * means another begin() is mid-flight, reported as already running.
     */
    private function beginLock(): ?Lock
    {
        try {
            $lock = Cache::lock(self::BEGIN_LOCK_KEY, self::BEGIN_LOCK_TTL_SECONDS);
        } catch (Error|BadMethodCallException) {
            return null;
        }

        try {
            $lock->block(self::BEGIN_LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw StorageMigrationException::alreadyRunning();
        }

        return $lock;
    }

    /**
     * Same store posture as beginLock(); a lock held past the wait means
     * another driver is mid-row (LockTimeoutException).
     */
    private function rowLock(StorageMigrationRun $run): ?Lock
    {
        try {
            $lock = Cache::lock(self::ROW_LOCK_KEY.$run->getKey(), self::ROW_LOCK_TTL_SECONDS);
        } catch (Error|BadMethodCallException) {
            return null;
        }

        $lock->block(self::ROW_LOCK_WAIT_SECONDS);

        return $lock;
    }

    private function isActive(StorageMigrationRun $run): bool
    {
        return in_array($run->status, [StorageMigrationRun::STATUS_PENDING, StorageMigrationRun::STATUS_RUNNING], true);
    }

    private function isProblem(MediaMigrationStatus $status): bool
    {
        return in_array($status, [
            MediaMigrationStatus::MissingSource,
            MediaMigrationStatus::Mismatch,
            MediaMigrationStatus::ChangedConcurrently,
            MediaMigrationStatus::Failed,
        ], true);
    }
}
