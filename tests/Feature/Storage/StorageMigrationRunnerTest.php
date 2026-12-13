<?php

use App\Models\Setting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Jobs\RunStorageMigrationJob;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/*
|--------------------------------------------------------------------------
| Storage migration runner + queue job
|--------------------------------------------------------------------------
|
| The runner walks every media row on the scanned disk (trashed included)
| in id order from the cursor, records each outcome exactly once, holds the
| single-active-run lock through the run status, and points new uploads at
| the target when a migrate run begins.
|
*/

// SettingService writes through the consumer's App\Models\Setting.
if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

class StorageRunnerOwner extends Model implements HasMedia
{
    use InteractsWithMedia;
}

beforeEach(function (): void {
    foreach (['sk_src', 'sk_dst', 'sk_other', 'r2'] as $disk) {
        config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => storage_path("app/{$disk}")]);
        Storage::fake($disk);
    }
});

/**
 * A media row whose single original lives on `$disk`; `$bytes` overrides
 * what is stored (a corrupted copy), null stores nothing (missing).
 *
 * @param  array<string, mixed>  $attributes
 */
function storageRunnerMedia(string $disk = 'sk_src', array $attributes = [], string|false|null $bytes = false): TestMedia
{
    $media = new TestMedia;
    $media->forceFill(array_merge([
        'model_type' => StorageRunnerOwner::class,
        'model_id' => 1,
        'uuid' => (string) Str::uuid(),
        'collection_name' => 'files',
        'name' => 'doc',
        'file_name' => 'doc.bin',
        'mime_type' => 'application/octet-stream',
        'disk' => $disk,
        'conversions_disk' => $disk,
        'size' => 16,
        'manipulations' => [],
        'custom_properties' => [],
        'generated_conversions' => [],
        'responsive_images' => [],
    ], $attributes));
    $media->save();

    if ($bytes !== null) {
        Storage::disk($disk)->put(storageRunnerKey($media), $bytes === false ? random_bytes((int) $media->size) : $bytes);
    }

    return $media;
}

/** The original's key, i.e. MediaManifest's `original` entry. */
function storageRunnerKey(TestMedia $media): string
{
    return $media->getPathRelativeToRoot();
}

function storageRunnerDisk(TestMedia $media): string
{
    return (string) DB::table('media')->where('id', $media->id)->value('disk');
}

function storageRunner(): StorageMigrationRunner
{
    return app(StorageMigrationRunner::class);
}

function storageRunnerMediaDiskSetting(): ?string
{
    $value = TestSetting::query()->where('group', 'storage')->where('key', 'media_disk')->value('value');

    return $value === null ? null : (string) $value;
}

/**
 * @return array<string, int|null>
 */
function storageRunnerCounters(StorageMigrationRun $run): array
{
    return $run->only(['total', 'processed', 'migrated', 'skipped', 'missing', 'mismatched', 'failed', 'remaining_on_source']);
}

// ── Full run ───────────────────────────────────────────────────────────────

it('migrates every row, keeps a corrupted row on the source and reports it with exact counters', function (): void {
    $first = storageRunnerMedia();
    $corrupted = storageRunnerMedia(bytes: 'short');
    $trashed = storageRunnerMedia();
    $trashed->delete();
    $last = storageRunnerMedia();
    $elsewhere = storageRunnerMedia('sk_other');

    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);

    expect($run->status)->toBe(StorageMigrationRun::STATUS_PENDING)
        ->and($run->total)->toBe(4);

    expect(storageRunner()->runChunk($run))->toBeTrue();

    $run->refresh();

    expect($run->status)->toBe(StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS)
        ->and(storageRunnerCounters($run))->toBe([
            'total' => 4,
            'processed' => 4,
            'migrated' => 3,
            'skipped' => 0,
            'missing' => 0,
            'mismatched' => 1,
            'failed' => 0,
            'remaining_on_source' => 1,
        ])
        ->and($run->cursor_media_id)->toBe($last->id)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->report)->toHaveCount(1)
        ->and($run->report[0])->toMatchArray([
            'media_id' => $corrupted->id,
            'status' => 'mismatch',
            'key' => storageRunnerKey($corrupted),
        ])
        ->and(storageRunnerDisk($corrupted))->toBe('sk_src')
        ->and(storageRunnerDisk($first))->toBe('sk_dst')
        ->and(storageRunnerDisk($trashed))->toBe('sk_dst')
        ->and(storageRunnerDisk($last))->toBe('sk_dst')
        ->and(storageRunnerDisk($elsewhere))->toBe('sk_other');
});

it('resumes from the cursor and never revisits a row behind it', function (): void {
    $rows = collect(range(1, 4))->map(fn () => storageRunnerMedia());
    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);

    expect(storageRunner()->runChunk($run, 2))->toBeFalse();

    $run->refresh();

    expect($run->status)->toBe(StorageMigrationRun::STATUS_RUNNING)
        ->and($run->processed)->toBe(2)
        ->and($run->cursor_media_id)->toBe($rows[1]->id)
        ->and($run->finished_at)->toBeNull();

    // Put an already-handled row back on the source: the rerun must not see it.
    DB::table('media')->where('id', $rows[0]->id)->update(['disk' => 'sk_src', 'conversions_disk' => 'sk_src']);

    expect(storageRunner()->runChunk(StorageMigrationRun::query()->findOrFail($run->id)))->toBeTrue();

    $run->refresh();

    expect($run->processed)->toBe(4)
        ->and($run->migrated)->toBe(4)
        ->and($run->remaining_on_source)->toBe(1)
        ->and($run->status)->toBe(StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS)
        ->and(storageRunnerDisk($rows[0]))->toBe('sk_src')
        ->and(storageRunnerDisk($rows[3]))->toBe('sk_dst');
});

it('does not loop on a row that fails every time', function (): void {
    storageRunnerMedia();
    // A generated conversion the owner no longer registers: the manifest
    // throws on every attempt.
    $failing = storageRunnerMedia(attributes: ['generated_conversions' => ['retired' => true]]);
    $missing = storageRunnerMedia(bytes: null);
    storageRunnerMedia();

    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);

    $calls = 0;

    do {
        $calls++;
        $finished = storageRunner()->runChunk($run, 1);
    } while (! $finished && $calls < 20);

    $run->refresh();

    expect($finished)->toBeTrue()
        ->and($calls)->toBe(4)
        ->and($run->processed)->toBe(4)
        ->and($run->migrated)->toBe(2)
        ->and($run->failed)->toBe(1)
        ->and($run->missing)->toBe(1)
        ->and($run->remaining_on_source)->toBe(2)
        ->and(collect($run->report)->pluck('status', 'media_id')->all())->toBe([
            $failing->id => 'failed',
            $missing->id => 'missing_source',
        ])
        ->and(collect($run->report)->firstWhere('media_id', $failing->id)['message'])->not->toBeEmpty();
});

it('caps the report at 500 entries while the counters stay exact', function (): void {
    $run = StorageMigrationRun::query()->create([
        'mode' => StorageMigrationRun::MODE_MIGRATE,
        'from_disk' => 'sk_src',
        'to_disk' => 'sk_dst',
        'status' => StorageMigrationRun::STATUS_RUNNING,
        'report' => array_fill(0, StorageMigrationRunner::REPORT_LIMIT, ['media_id' => 0, 'status' => 'failed', 'key' => null, 'message' => null]),
        'failed' => StorageMigrationRunner::REPORT_LIMIT,
        'processed' => StorageMigrationRunner::REPORT_LIMIT,
    ]);
    storageRunnerMedia(bytes: null);

    expect(storageRunner()->runChunk($run))->toBeTrue();

    $run->refresh();

    expect($run->report)->toHaveCount(StorageMigrationRunner::REPORT_LIMIT)
        ->and($run->missing)->toBe(1)
        ->and($run->processed)->toBe(StorageMigrationRunner::REPORT_LIMIT + 1);
});

it('verifies the rows on a disk and flags a missing object, without touching any row', function (): void {
    $ok = storageRunnerMedia('sk_dst');
    storageRunnerMedia('sk_dst');
    $gone = storageRunnerMedia('sk_dst', bytes: null);
    storageRunnerMedia('sk_src');

    $run = storageRunner()->begin(StorageMigrationRun::MODE_VERIFY, 'sk_src', 'sk_dst', null);

    expect($run->from_disk)->toBeNull()
        ->and($run->total)->toBe(3)
        ->and(storageRunner()->runChunk($run))->toBeTrue();

    $run->refresh();

    expect($run->status)->toBe(StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS)
        ->and($run->migrated)->toBe(2)
        ->and($run->missing)->toBe(1)
        ->and($run->remaining_on_source)->toBe(0)
        ->and($run->report[0]['media_id'])->toBe($gone->id)
        ->and(storageRunnerDisk($ok))->toBe('sk_dst')
        ->and(storageRunnerMediaDiskSetting())->toBeNull();
});

// ── begin(): lock, preflight, setting flip ─────────────────────────────────

it('resumes the active run for the same pair and refuses any other run while it is active', function (): void {
    storageRunnerMedia();
    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', 'user-1');

    $again = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', 'user-2');

    // wasRecentlyCreated tells a caller (CLI) that begin() resumed.
    expect($again->id)->toBe($run->id)
        ->and($run->wasRecentlyCreated)->toBeTrue()
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and($again->started_by_user_id)->toBe('user-1')
        ->and(StorageMigrationRun::query()->count())->toBe(1);

    foreach ([
        [StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_other'],
        [StorageMigrationRun::MODE_MIGRATE, 'sk_other', 'sk_dst'],
        [StorageMigrationRun::MODE_VERIFY, null, 'sk_dst'],
    ] as [$mode, $from, $to]) {
        expect(fn () => storageRunner()->begin($mode, $from, $to, null))
            ->toThrow(fn (StorageMigrationException $e) => expect($e->reason)->toBe(StorageMigrationException::ALREADY_RUNNING));
    }

    storageRunner()->runChunk($run);

    $next = storageRunner()->begin(StorageMigrationRun::MODE_VERIFY, null, 'sk_dst', null);

    expect($next->id)->not->toBe($run->id)
        ->and(StorageMigrationRun::query()->count())->toBe(2);
});

it('points new uploads at a kit target on migrate begin and leaves the setting alone on refusal', function (): void {
    storageRunnerMedia();

    storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'r2', null);

    expect(storageRunnerMediaDiskSetting())->toBe('r2')
        ->and(config('media-library.disk_name'))->toBe('r2');

    expect(fn () => storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'do', null))
        ->toThrow(StorageMigrationException::class);

    expect(storageRunnerMediaDiskSetting())->toBe('r2')
        ->and(config('media-library.disk_name'))->toBe('r2');
});

it('does not touch the media disk setting for a disk outside the kit list', function (): void {
    storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);

    expect(storageRunnerMediaDiskSetting())->toBeNull()
        ->and(config('media-library.disk_name'))->toBe('public');
});

it('creates no run and flips nothing when begin is refused before it starts', function (string $mode, ?string $from, string $to, string $reason): void {
    storageRunnerMedia();

    expect(fn () => storageRunner()->begin($mode, $from, $to, null))
        ->toThrow(fn (StorageMigrationException $e) => expect($e->reason)->toBe($reason));

    expect(StorageMigrationRun::query()->count())->toBe(0)
        ->and(storageRunnerMediaDiskSetting())->toBeNull();
})->with([
    'same disk' => [StorageMigrationRun::MODE_MIGRATE, 'r2', 'r2', StorageMigrationException::SAME_DISK],
    'unknown migrate target' => [StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'nope', StorageMigrationException::UNKNOWN_DISK],
    'unknown verify disk' => [StorageMigrationRun::MODE_VERIFY, null, 'nope', StorageMigrationException::UNKNOWN_DISK],
]);

// ── Queue job ──────────────────────────────────────────────────────────────

it('fails a run instead of continuing when its disks were re-pointed after begin', function (string $mode): void {
    $media = storageRunnerMedia();
    $run = $mode === StorageMigrationRun::MODE_MIGRATE
        ? storageRunner()->begin($mode, 'sk_src', 'sk_dst', null)
        : storageRunner()->begin($mode, null, 'sk_src', null);

    // e.g. a worker that booted before the bucket was changed in Settings.
    $changed = $mode === StorageMigrationRun::MODE_MIGRATE ? 'sk_dst' : 'sk_src';
    config()->set("filesystems.disks.{$changed}.root", storage_path("app/{$changed}-new-bucket"));

    expect(storageRunner()->runChunk($run))->toBeTrue()
        ->and($run->refresh()->status)->toBe(StorageMigrationRun::STATUS_FAILED)
        ->and($run->error)->toContain('configuration')
        ->and($run->processed)->toBe(0)
        ->and(storageRunnerDisk($media))->toBe('sk_src');
})->with([StorageMigrationRun::MODE_MIGRATE, StorageMigrationRun::MODE_VERIFY]);

it('fails a run whose target turned public at the same location after begin', function (): void {
    $media = storageRunnerMedia();
    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);

    // A worker whose config still has the target public: Preflight approved
    // a private → private move, the copy would publish the files.
    config()->set('filesystems.disks.sk_dst.visibility', 'public');

    expect(storageRunner()->runChunk($run))->toBeTrue()
        ->and($run->refresh()->status)->toBe(StorageMigrationRun::STATUS_FAILED)
        ->and($run->processed)->toBe(0)
        ->and(storageRunnerDisk($media))->toBe('sk_src');
});

it('leaves a row to the driver holding the run lock instead of copying it twice', function (): void {
    $media = storageRunnerMedia();
    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);
    Sleep::fake(syncWithCarbon: true);

    $held = Cache::lock('sk:storage-migration:run:'.$run->id, 600);
    $held->get();

    expect(storageRunner()->runChunk($run))->toBeFalse()
        ->and($run->refresh()->processed)->toBe(0)
        ->and(storageRunnerDisk($media))->toBe('sk_src');

    $held->release();

    expect(storageRunner()->runChunk($run))->toBeTrue()
        ->and($run->refresh()->status)->toBe(StorageMigrationRun::STATUS_COMPLETED)
        ->and(storageRunnerDisk($media))->toBe('sk_dst');
});

it('re-dispatches itself chunk by chunk until the run finishes, once per run', function (): void {
    Queue::fake();

    foreach (range(1, RunStorageMigrationJob::CHUNK + 1) as $ignored) {
        storageRunnerMedia(attributes: ['size' => 4]);
    }

    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);

    RunStorageMigrationJob::dispatch($run->id);
    RunStorageMigrationJob::dispatch($run->id); // unique per run: dropped

    Queue::assertPushed(RunStorageMigrationJob::class, 1);

    // Handle the pushed instances: they hold the unique lock like a real worker.
    Queue::pushed(RunStorageMigrationJob::class)->last()->handle(storageRunner());

    expect($run->refresh()->processed)->toBe(RunStorageMigrationJob::CHUNK)
        ->and($run->status)->toBe(StorageMigrationRun::STATUS_RUNNING);

    Queue::assertPushed(RunStorageMigrationJob::class, 2);

    Queue::pushed(RunStorageMigrationJob::class)->last()->handle(storageRunner());

    expect($run->refresh()->status)->toBe(StorageMigrationRun::STATUS_COMPLETED)
        ->and($run->processed)->toBe(RunStorageMigrationJob::CHUNK + 1)
        ->and($run->remaining_on_source)->toBe(0);

    Queue::assertPushed(RunStorageMigrationJob::class, 2);
    Queue::assertPushed(RunStorageMigrationJob::class, fn (RunStorageMigrationJob $job) => $job->runId === $run->id);
});

it('marks an active run failed from failed() and never overwrites a finished run', function (): void {
    $run = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_dst', null);

    (new RunStorageMigrationJob($run->id))->failed(new RuntimeException('worker died'));

    $run->refresh();

    expect($run->status)->toBe(StorageMigrationRun::STATUS_FAILED)
        ->and($run->error)->toBe('worker died')
        ->and($run->finished_at)->not->toBeNull()
        ->and(storageRunner()->runChunk($run))->toBeTrue()
        ->and($run->refresh()->status)->toBe(StorageMigrationRun::STATUS_FAILED);

    // The failed run no longer holds the lock.
    $next = storageRunner()->begin(StorageMigrationRun::MODE_MIGRATE, 'sk_src', 'sk_other', null);
    storageRunner()->runChunk($next);

    (new RunStorageMigrationJob($next->id))->failed(new RuntimeException('late redelivery'));

    expect($next->refresh()->status)->toBe(StorageMigrationRun::STATUS_COMPLETED)
        ->and($next->error)->toBeNull();
});
