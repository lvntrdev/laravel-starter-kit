<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Jobs\RunStorageMigrationJob;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;
use Lvntr\StarterKit\Domain\Storage\Support\RcloneTransfer;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Lvntr\StarterKit\Http\Requests\Admin\Settings\StorageMigrationRequest;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Throwable;

/**
 * Settings > Storage: start / verify a storage-provider migration and poll it.
 *
 * Every route sits behind `check.permission:settings.update` (status too: it
 * exposes the disk layout). The run itself is processed by
 * RunStorageMigrationJob on the queue; a `sync` queue would run the whole
 * migration inside this request, so start/verify refuse it BEFORE begin()
 * (which already flips `storage.media_disk`) — the CLI is the way there.
 *
 * Engine refusals answer 422 with a scalar `errors.reason` (I2 reason or
 * `queue_sync`); the message is its `sk-storage.reason.*` translation.
 */
class StorageMigrationController extends Controller
{
    public const REASON_QUEUE_SYNC = 'queue_sync';

    public function __construct(
        private readonly StorageMigrationRunner $runner,
    ) {}

    /**
     * `last` is the latest finished MIGRATE run and `last_verify` the latest
     * finished verify run, so a verify after a migration never hides the
     * migration result (the card shows both and preselects `last`'s pair).
     */
    public function status(): ApiResponse
    {
        $finished = fn () => StorageMigrationRun::query()
            ->whereNotIn('status', [StorageMigrationRun::STATUS_PENDING, StorageMigrationRun::STATUS_RUNNING])
            ->latest('id');

        return ApiResponse::success([
            'active' => $this->present(StorageMigrationRun::query()->active()->latest('id')->first()),
            'last' => $this->present($finished()->where('mode', StorageMigrationRun::MODE_MIGRATE)->first()),
            'last_verify' => $this->present($finished()->where('mode', StorageMigrationRun::MODE_VERIFY)->first()),
            'disks' => array_map(static fn (string $disk): array => [
                'value' => $disk,
                'configured' => StorageDisks::isConfigured($disk),
            ], StorageDisks::KIT),
            'queue_sync' => $this->queueIsSync(),
            'rclone' => RcloneTransfer::binary() !== null,
        ]);
    }

    public function start(StorageMigrationRequest $request): ApiResponse
    {
        return $this->begin(
            $request,
            StorageMigrationRun::MODE_MIGRATE,
            $request->string('from')->toString(),
            $request->string('to')->toString(),
        );
    }

    public function verify(StorageMigrationRequest $request): ApiResponse
    {
        return $this->begin($request, StorageMigrationRun::MODE_VERIFY, null, $request->string('disk')->toString());
    }

    private function begin(Request $request, string $mode, ?string $from, string $to): ApiResponse
    {
        if ($this->queueIsSync()) {
            return $this->refuse(self::REASON_QUEUE_SYNC, __('sk-storage.reason.'.self::REASON_QUEUE_SYNC));
        }

        $userId = $request->user()?->getAuthIdentifier();

        try {
            $run = $this->runner->begin($mode, $from, $to, $userId === null ? null : (string) $userId);
        } catch (StorageMigrationException $e) {
            return $this->refuse($e->reason, $e->getMessage());
        }

        // Unique per run: a resumed run whose job is still queued is not doubled.
        // begin() has already committed the run (and the media_disk flip); a
        // queue backend that refuses the job would leave it pending with
        // nothing to drive it, blocking every later start. Fail it instead,
        // so the next start creates a fresh run that resumes the copy. A
        // resumed run already has a driver (a queued job, the CLI): a failed
        // supplementary dispatch leaves it to that driver.
        try {
            RunStorageMigrationJob::dispatch($run->id);
        } catch (Throwable $e) {
            if (! $run->wasRecentlyCreated) {
                throw $e;
            }

            StorageMigrationRun::query()
                ->whereKey($run->id)
                ->active()
                ->update([
                    'status' => StorageMigrationRun::STATUS_FAILED,
                    'error' => 'The job could not be queued: '.$e->getMessage(),
                    'finished_at' => now(),
                ]);

            throw $e;
        }

        return ApiResponse::created(['run' => $this->present($run)]);
    }

    private function refuse(string $reason, string $message): ApiResponse
    {
        return ApiResponse::error($message, 422)->errors(['reason' => $reason]);
    }

    private function queueIsSync(): bool
    {
        $connection = config('queue.default');

        return is_string($connection) && config("queue.connections.{$connection}.driver") === 'sync';
    }

    /**
     * The I10 Run shape — an explicit whitelist, so the resume cursor and the
     * starter's user id never leave the server.
     *
     * @return array<string, mixed>|null
     */
    private function present(?StorageMigrationRun $run): ?array
    {
        if ($run === null) {
            return null;
        }

        return [
            'id' => $run->id,
            'mode' => $run->mode,
            'from_disk' => $run->from_disk,
            'to_disk' => $run->to_disk,
            'status' => $run->status,
            'total' => $run->total,
            'processed' => $run->processed,
            'migrated' => $run->migrated,
            'skipped' => $run->skipped,
            'missing' => $run->missing,
            'mismatched' => $run->mismatched,
            'failed' => $run->failed,
            'remaining_on_source' => $run->remaining_on_source,
            'report' => array_values(array_map(static fn (array $row): array => [
                'media_id' => (int) ($row['media_id'] ?? 0),
                'status' => (string) ($row['status'] ?? ''),
                'key' => isset($row['key']) ? (string) $row['key'] : null,
                'message' => isset($row['message']) ? (string) $row['message'] : null,
            ], $run->report ?? [])),
            'error' => $run->error,
            'started_at' => to_api_date($run->started_at),
            'finished_at' => to_api_date($run->finished_at),
        ];
    }
}
