<?php

use App\Models\Setting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/*
|--------------------------------------------------------------------------
| sk:storage-migrate / sk:storage-purge-source
|--------------------------------------------------------------------------
|
| Thin CLI over the runner and the purge action: option validation, the
| exit-code contract (0 only for a `completed` run / a purge that kept
| nothing) and the purge's dry-run, confirmation and production guards.
|
*/

// SettingService (injected into the runner) writes through App\Models\Setting.
if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

class StorageCommandsOwner extends Model implements HasMedia
{
    use InteractsWithMedia;
}

const STORAGE_CMD_SRC = 'sk_cmd_src';
const STORAGE_CMD_DST = 'sk_cmd_dst';

beforeEach(function (): void {
    foreach ([STORAGE_CMD_SRC, STORAGE_CMD_DST] as $disk) {
        config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => storage_path("app/{$disk}")]);
        Storage::fake($disk);
    }
});

/**
 * A media row whose single original lives on `$disk`; `$bytes` overrides the
 * stored contents (a corrupted copy), null stores nothing (missing).
 */
function storageCmdMedia(string $disk = STORAGE_CMD_SRC, string|false|null $bytes = false): TestMedia
{
    $media = new TestMedia;
    $media->forceFill([
        'model_type' => StorageCommandsOwner::class,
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
    ]);
    $media->save();

    if ($bytes !== null) {
        Storage::disk($disk)->put($media->getPathRelativeToRoot(), $bytes === false ? random_bytes(16) : $bytes);
    }

    return $media;
}

/**
 * A row already migrated to the target, its keys present on both disks, plus
 * a completed migrate run followed by a green verify — purge preconditions met.
 *
 * @return list<string> the row's keys
 */
function storageCmdPurgeReady(): array
{
    $media = storageCmdMedia(STORAGE_CMD_DST);
    $keys = array_column(MediaManifest::for($media), 'key');

    foreach ($keys as $key) {
        Storage::disk(STORAGE_CMD_SRC)->put($key, (string) Storage::disk(STORAGE_CMD_DST)->get($key));
    }

    storageCmdRun(StorageMigrationRun::MODE_MIGRATE, '2026-12-13 10:00:00');
    storageCmdRun(StorageMigrationRun::MODE_VERIFY, '2026-12-13 10:05:00');

    return $keys;
}

function storageCmdRun(string $mode, string $finishedAt): StorageMigrationRun
{
    return StorageMigrationRun::query()->create([
        'mode' => $mode,
        'from_disk' => $mode === StorageMigrationRun::MODE_MIGRATE ? STORAGE_CMD_SRC : null,
        'to_disk' => STORAGE_CMD_DST,
        // As StorageMigrationRunner::begin() stamps it; the purge checks it.
        'disk_fingerprint' => $mode === StorageMigrationRun::MODE_MIGRATE
            ? StorageDisks::fingerprint(STORAGE_CMD_SRC, STORAGE_CMD_DST)
            : StorageDisks::fingerprint(STORAGE_CMD_DST),
        'status' => StorageMigrationRun::STATUS_COMPLETED,
        'started_at' => $finishedAt,
        'finished_at' => $finishedAt,
    ]);
}

/**
 * @param  list<string>  $keys
 */
function storageCmdAllOnSource(array $keys): bool
{
    foreach ($keys as $key) {
        if (! Storage::disk(STORAGE_CMD_SRC)->exists($key)) {
            return false;
        }
    }

    return $keys !== [];
}

function storageCmdConfirmation(): string
{
    return 'Permanently delete the copies on ['.STORAGE_CMD_SRC.'] that ['.STORAGE_CMD_DST.'] holds? This cannot be undone.';
}

// ── sk:storage-migrate ─────────────────────────────────────────────────────

it('exits 0 when the migrate run completes cleanly', function (): void {
    storageCmdMedia();
    storageCmdMedia();
    storageCmdMedia();

    $this->artisan('sk:storage-migrate', ['--from' => STORAGE_CMD_SRC, '--to' => STORAGE_CMD_DST, '--chunk' => 2])
        ->assertExitCode(0);

    $run = StorageMigrationRun::query()->sole();

    expect($run->status)->toBe(StorageMigrationRun::STATUS_COMPLETED)
        ->and($run->processed)->toBe(3)
        ->and($run->migrated)->toBe(3);
});

it('exits 1 and prints the problem rows when the run completes with errors', function (): void {
    storageCmdMedia();
    $corrupted = storageCmdMedia(bytes: 'short');

    $this->artisan('sk:storage-migrate', ['--from' => STORAGE_CMD_SRC, '--to' => STORAGE_CMD_DST])
        ->expectsOutputToContain($corrupted->getPathRelativeToRoot())
        ->assertExitCode(1);

    expect(StorageMigrationRun::query()->sole()->status)->toBe(StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS);
});

it('resumes the active run for the same pair and says so', function (): void {
    storageCmdMedia();
    $active = StorageMigrationRun::query()->create([
        'mode' => StorageMigrationRun::MODE_MIGRATE,
        'from_disk' => STORAGE_CMD_SRC,
        'to_disk' => STORAGE_CMD_DST,
        'status' => StorageMigrationRun::STATUS_PENDING,
        'total' => 1,
    ]);

    $this->artisan('sk:storage-migrate', ['--from' => STORAGE_CMD_SRC, '--to' => STORAGE_CMD_DST])
        ->expectsOutputToContain("Resuming active run #{$active->id}")
        ->assertExitCode(0);

    expect(StorageMigrationRun::query()->count())->toBe(1)
        ->and($active->refresh()->status)->toBe(StorageMigrationRun::STATUS_COMPLETED);
});

it('verifies a disk: exits 0 when every object is present, 1 when one is missing', function (): void {
    storageCmdMedia(STORAGE_CMD_DST);

    $this->artisan('sk:storage-migrate', ['--verify' => STORAGE_CMD_DST])->assertExitCode(0);

    storageCmdMedia(STORAGE_CMD_DST, bytes: null);

    $this->artisan('sk:storage-migrate', ['--verify' => STORAGE_CMD_DST])->assertExitCode(1);

    $runs = StorageMigrationRun::query()->orderBy('id')->get();

    expect($runs->pluck('mode')->all())->toBe([StorageMigrationRun::MODE_VERIFY, StorageMigrationRun::MODE_VERIFY])
        ->and($runs->pluck('status')->all())->toBe([StorageMigrationRun::STATUS_COMPLETED, StorageMigrationRun::STATUS_COMPLETED_WITH_ERRORS])
        ->and($runs[1]->missing)->toBe(1);
});

it('rejects invalid option combinations with exit 1 and starts no run', function (array $options): void {
    storageCmdMedia();

    $this->artisan('sk:storage-migrate', $options)->assertExitCode(1);

    expect(StorageMigrationRun::query()->count())->toBe(0);
})->with([
    'no options' => [[]],
    'only --from' => [['--from' => STORAGE_CMD_SRC]],
    'only --to' => [['--to' => STORAGE_CMD_DST]],
    'migrate and verify together' => [['--from' => STORAGE_CMD_SRC, '--to' => STORAGE_CMD_DST, '--verify' => STORAGE_CMD_DST]],
    'zero chunk' => [['--from' => STORAGE_CMD_SRC, '--to' => STORAGE_CMD_DST, '--chunk' => '0']],
    'non-numeric chunk' => [['--from' => STORAGE_CMD_SRC, '--to' => STORAGE_CMD_DST, '--chunk' => 'abc']],
]);

it('prints the engine refusal and exits 1', function (): void {
    $this->artisan('sk:storage-migrate', ['--from' => STORAGE_CMD_SRC, '--to' => STORAGE_CMD_SRC])
        ->expectsOutputToContain('same_disk')
        ->assertExitCode(1);

    $this->artisan('sk:storage-migrate', ['--verify' => 'sk_cmd_undefined'])
        ->expectsOutputToContain('unknown_disk')
        ->assertExitCode(1);

    expect(StorageMigrationRun::query()->count())->toBe(0);
});

// ── sk:storage-purge-source ────────────────────────────────────────────────

it('deletes nothing on --dry-run and reports what would go', function (): void {
    $keys = storageCmdPurgeReady();

    $this->artisan('sk:storage-purge-source', ['--source' => STORAGE_CMD_SRC, '--target' => STORAGE_CMD_DST, '--dry-run' => true])
        ->expectsOutputToContain('would delete')
        ->assertExitCode(0);

    expect(storageCmdAllOnSource($keys))->toBeTrue();
});

it('purges after confirmation when the preconditions hold', function (): void {
    $keys = storageCmdPurgeReady();

    $this->artisan('sk:storage-purge-source', ['--source' => STORAGE_CMD_SRC, '--target' => STORAGE_CMD_DST])
        ->expectsConfirmation(storageCmdConfirmation(), 'yes')
        ->assertExitCode(0);

    foreach ($keys as $key) {
        expect(Storage::disk(STORAGE_CMD_SRC)->exists($key))->toBeFalse()
            ->and(Storage::disk(STORAGE_CMD_DST)->exists($key))->toBeTrue();
    }
});

it('deletes nothing when the confirmation is declined', function (): void {
    $keys = storageCmdPurgeReady();

    $this->artisan('sk:storage-purge-source', ['--source' => STORAGE_CMD_SRC, '--target' => STORAGE_CMD_DST])
        ->expectsConfirmation(storageCmdConfirmation(), 'no')
        ->assertExitCode(1);

    expect(storageCmdAllOnSource($keys))->toBeTrue();
});

it('refuses with exit 1 when a purge precondition is unmet', function (): void {
    $keys = storageCmdPurgeReady();
    storageCmdMedia(STORAGE_CMD_SRC);

    $this->artisan('sk:storage-purge-source', ['--source' => STORAGE_CMD_SRC, '--target' => STORAGE_CMD_DST])
        ->expectsConfirmation(storageCmdConfirmation(), 'yes')
        ->expectsOutputToContain('purge_precondition')
        ->assertExitCode(1);

    expect(storageCmdAllOnSource($keys))->toBeTrue();
});

it('exits 1 when a source object has to be kept', function (): void {
    $keys = storageCmdPurgeReady();
    Storage::disk(STORAGE_CMD_DST)->put($keys[0], 'different-size-copy');

    $this->artisan('sk:storage-purge-source', ['--source' => STORAGE_CMD_SRC, '--target' => STORAGE_CMD_DST, '--dry-run' => true])
        ->expectsOutputToContain($keys[0])
        ->assertExitCode(1);

    expect(storageCmdAllOnSource($keys))->toBeTrue();
});

it('refuses in production without --force, before asking or deleting', function (): void {
    $keys = storageCmdPurgeReady();
    $this->app->detectEnvironment(fn (): string => 'production');

    $this->artisan('sk:storage-purge-source', ['--source' => STORAGE_CMD_SRC, '--target' => STORAGE_CMD_DST])
        ->expectsOutputToContain('--force')
        ->assertExitCode(1);

    expect(storageCmdAllOnSource($keys))->toBeTrue();
});

it('still asks for confirmation in production with --force', function (): void {
    $keys = storageCmdPurgeReady();
    $this->app->detectEnvironment(fn (): string => 'production');

    $this->artisan('sk:storage-purge-source', ['--source' => STORAGE_CMD_SRC, '--target' => STORAGE_CMD_DST, '--force' => true])
        ->expectsConfirmation(storageCmdConfirmation(), 'no')
        ->assertExitCode(1);

    expect(storageCmdAllOnSource($keys))->toBeTrue();
});

it('requires both --source and --target', function (array $options): void {
    $this->artisan('sk:storage-purge-source', $options + ['--dry-run' => true])->assertExitCode(1);
})->with([
    'no source' => [['--target' => STORAGE_CMD_DST]],
    'no target' => [['--source' => STORAGE_CMD_SRC]],
]);
