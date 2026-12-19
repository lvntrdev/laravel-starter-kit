<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\Storage\Actions\PurgeSourceAction;
use Lvntr\StarterKit\Domain\Storage\DTOs\PurgeReport;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/*
|--------------------------------------------------------------------------
| Source purge — the engine's only destructive step
|--------------------------------------------------------------------------
|
| Refuses unless nothing references the source, a green verify of the
| target is newer than the latest migrate and neither disk was repointed
| since those runs; then deletes, one key at a time, only the source
| objects the target holds with the same size and SHA-256.
|
*/

class PurgeSourceActionOwner extends Model implements HasMedia
{
    use InteractsWithMedia;

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb');
    }
}

/** Source disk double: runs a side effect after each non-probe delete. */
class PurgeSourceDeleteHook extends FilesystemAdapter
{
    public ?Closure $afterDelete = null;

    public static function over(string $disk): self
    {
        /** @var FilesystemAdapter $fake */
        $fake = Storage::disk($disk);
        $double = new self($fake->getDriver(), $fake->getAdapter(), $fake->getConfig());
        Storage::set($disk, $double);

        return $double;
    }

    public function delete($paths)
    {
        $result = parent::delete($paths);

        if ($this->afterDelete !== null && ! str_starts_with((string) (is_array($paths) ? $paths[0] : $paths), '.sk-purge-probe-')) {
            ($this->afterDelete)();
        }

        return $result;
    }
}

const PURGE_SRC = 'sk_purge_src';
const PURGE_DST = 'sk_purge_dst';
const PURGE_OTHER = 'sk_purge_other';

beforeEach(function (): void {
    foreach ([PURGE_SRC, PURGE_DST, PURGE_OTHER] as $disk) {
        config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => storage_path("app/{$disk}")]);
        Storage::fake($disk);
    }
});

/**
 * A media row living on the target, with a generated conversion and one
 * responsive image unless overridden.
 *
 * @param  array<string, mixed>  $attributes
 */
function purgeSourceMedia(array $attributes = []): TestMedia
{
    $media = new TestMedia;
    $media->forceFill(array_merge([
        'model_type' => PurgeSourceActionOwner::class,
        'model_id' => 1,
        'uuid' => (string) Str::uuid(),
        'collection_name' => 'files',
        'name' => 'photo',
        'file_name' => 'photo.jpg',
        'mime_type' => 'image/jpeg',
        'disk' => PURGE_DST,
        'conversions_disk' => PURGE_DST,
        'size' => 3,
        'manipulations' => [],
        'custom_properties' => [],
        'generated_conversions' => ['thumb' => true],
        'responsive_images' => ['media_library_original' => ['urls' => ['photo___media_library_original_10_10.jpg']]],
    ], $attributes));
    $media->save();

    return $media;
}

/**
 * Writes every manifest key of the row to each given disk.
 *
 * @param  list<string>  $disks
 * @return list<string>
 */
function purgeSourceSeed(TestMedia $media, array $disks = [PURGE_SRC, PURGE_DST], string $contents = 'abc'): array
{
    $keys = array_column(MediaManifest::for($media), 'key');

    foreach ($disks as $disk) {
        foreach ($keys as $key) {
            Storage::disk($disk)->put($key, $contents);
        }
    }

    return $keys;
}

/** Stamps the disk fingerprint the way StorageMigrationRunner::begin() does. */
function purgeSourceRun(string $mode, string $status, ?string $finishedAt, ?string $from = PURGE_SRC, string $to = PURGE_DST): StorageMigrationRun
{
    $from = $mode === StorageMigrationRun::MODE_MIGRATE ? $from : null;

    return StorageMigrationRun::query()->create([
        'mode' => $mode,
        'from_disk' => $from,
        'to_disk' => $to,
        'disk_fingerprint' => StorageDisks::fingerprint(...array_filter([$from, $to], 'is_string')),
        'status' => $status,
        'started_at' => $finishedAt,
        'finished_at' => $finishedAt,
    ]);
}

/** Migrate src → dst, then a green verify of dst. */
function purgeSourceVerified(): void
{
    purgeSourceRun(StorageMigrationRun::MODE_MIGRATE, StorageMigrationRun::STATUS_COMPLETED, '2026-12-13 10:00:00');
    purgeSourceRun(StorageMigrationRun::MODE_VERIFY, StorageMigrationRun::STATUS_COMPLETED, '2026-12-13 10:05:00');
}

function purgeSourceRefusal(string $source = PURGE_SRC, string $target = PURGE_DST): ?StorageMigrationException
{
    try {
        (new PurgeSourceAction)->execute($source, $target, false);
    } catch (StorageMigrationException $e) {
        return $e;
    }

    return null;
}

/**
 * @param  list<string>  $keys
 */
function purgeSourceAllPresent(string $disk, array $keys): bool
{
    foreach ($keys as $key) {
        if (! Storage::disk($disk)->exists($key)) {
            return false;
        }
    }

    return true;
}

// ── Preconditions ──────────────────────────────────────────────────────────

it('refuses while a row, trashed included, still references the source', function (array $attributes): void {
    purgeSourceVerified();
    $keys = purgeSourceSeed(purgeSourceMedia());
    purgeSourceMedia($attributes);

    expect(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(purgeSourceAllPresent(PURGE_SRC, $keys))->toBeTrue();
})->with([
    'live row on the source' => [['disk' => PURGE_SRC, 'conversions_disk' => PURGE_SRC]],
    'trashed row on the source' => [['disk' => PURGE_SRC, 'conversions_disk' => PURGE_SRC, 'deleted_at' => '2026-12-13 09:00:00']],
    'trashed row with only conversions on the source' => [['conversions_disk' => PURGE_SRC, 'deleted_at' => '2026-12-13 09:00:00']],
]);

it('refuses unless the latest verify of the target is green and newer than the latest migrate', function (callable $arrange): void {
    $keys = purgeSourceSeed(purgeSourceMedia());
    $arrange();

    expect(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(purgeSourceAllPresent(PURGE_SRC, $keys))->toBeTrue();
})->with([
    'no verify run' => [fn () => purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00')],
    'red verify' => [function (): void {
        purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00');
        purgeSourceRun('verify', 'completed_with_errors', '2026-12-13 10:05:00');
    }],
    'failed verify' => [function (): void {
        purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00');
        purgeSourceRun('verify', 'failed', '2026-12-13 10:05:00');
    }],
    'older green verify masked by a newer red one' => [function (): void {
        purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00');
        purgeSourceRun('verify', 'completed', '2026-12-13 10:05:00');
        purgeSourceRun('verify', 'completed_with_errors', '2026-12-13 10:10:00');
    }],
    'verify older than the latest migrate' => [function (): void {
        purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00');
        purgeSourceRun('verify', 'completed', '2026-12-13 10:05:00');
        purgeSourceRun('migrate', 'completed', '2026-12-13 10:10:00');
    }],
    'verify of another disk' => [function (): void {
        purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00');
        purgeSourceRun('verify', 'completed', '2026-12-13 10:05:00', to: PURGE_OTHER);
    }],
    'no migrate run from this source' => [function (): void {
        purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00', from: PURGE_OTHER);
        purgeSourceRun('verify', 'completed', '2026-12-13 10:05:00');
    }],
]);

it('refuses once a disk points at another location than the recorded runs saw', function (string $moved): void {
    purgeSourceVerified();
    $media = purgeSourceMedia();
    $keys = purgeSourceSeed($media);
    $original = Storage::disk($moved);

    // Same keys, same bytes at the new location: only the fingerprint can tell.
    config()->set("filesystems.disks.{$moved}.root", Storage::disk(PURGE_OTHER)->path(''));
    Storage::set($moved, Storage::disk(PURGE_OTHER));
    purgeSourceSeed($media, [PURGE_OTHER]);

    expect(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(purgeSourceAllPresent(PURGE_SRC, $keys))->toBeTrue()
        ->and(purgeSourceAllPresent(PURGE_DST, $keys))->toBeTrue()
        ->and($original->allFiles())->toEqualCanonicalizing($keys);
})->with([
    'source repointed' => [PURGE_SRC],
    'target repointed' => [PURGE_DST],
]);

it('refuses a run row without a disk fingerprint', function (string $mode): void {
    purgeSourceVerified();
    $keys = purgeSourceSeed(purgeSourceMedia());
    StorageMigrationRun::query()->where('mode', $mode)->update(['disk_fingerprint' => null]);

    expect(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(purgeSourceAllPresent(PURGE_SRC, $keys))->toBeTrue();
})->with([
    'migrate run' => [StorageMigrationRun::MODE_MIGRATE],
    'verify run' => [StorageMigrationRun::MODE_VERIFY],
]);

it('refuses while any run is still in flight', function (): void {
    purgeSourceVerified();
    $keys = purgeSourceSeed(purgeSourceMedia());
    purgeSourceRun('migrate', 'running', null, from: PURGE_DST, to: PURGE_OTHER);

    expect(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(purgeSourceAllPresent(PURGE_SRC, $keys))->toBeTrue();
});

it('refuses the same disk name', function (): void {
    expect(purgeSourceRefusal(PURGE_DST, PURGE_DST)?->reason)->toBe('purge_precondition');
});

it('refuses two disk names that point at the same storage and leaves no probe behind', function (): void {
    config()->set('filesystems.disks.sk_purge_alias', ['driver' => 'local', 'root' => Storage::disk(PURGE_SRC)->path('')]);
    purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00', to: 'sk_purge_alias');
    purgeSourceRun('verify', 'completed', '2026-12-13 10:05:00', to: 'sk_purge_alias');
    $keys = purgeSourceSeed(purgeSourceMedia(['disk' => 'sk_purge_alias', 'conversions_disk' => 'sk_purge_alias']), [PURGE_SRC]);

    expect(purgeSourceRefusal(PURGE_SRC, 'sk_purge_alias')?->reason)->toBe('purge_precondition')
        ->and(purgeSourceAllPresent(PURGE_SRC, $keys))->toBeTrue()
        ->and(Storage::disk(PURGE_SRC)->allFiles())->toEqualCanonicalizing($keys);
});

// ── Per-object purge ───────────────────────────────────────────────────────

it('deletes only the source keys the target holds with the same size', function (): void {
    purgeSourceVerified();

    $verified = purgeSourceSeed(purgeSourceMedia());
    $trashed = purgeSourceSeed(purgeSourceMedia(['deleted_at' => '2026-12-13 09:00:00']));

    // Size mismatch on the conversion: original + responsive go, conversion stays.
    $mismatched = purgeSourceMedia();
    [$mismatchOriginal, $mismatchConversion, $mismatchResponsive] = purgeSourceSeed($mismatched);
    Storage::disk(PURGE_DST)->put($mismatchConversion, 'abcd');

    // Original on the source only: kept.
    $missing = purgeSourceMedia(['generated_conversions' => [], 'responsive_images' => []]);
    [$missingOnTarget] = purgeSourceSeed($missing, [PURGE_SRC]);

    // Uploaded straight to the target after the flip: nothing on the source, not counted.
    purgeSourceSeed(purgeSourceMedia(), [PURGE_DST]);

    // Conversions on a third disk: the stale source copy is not this purge's business.
    $thirdDisk = purgeSourceMedia(['conversions_disk' => PURGE_OTHER, 'responsive_images' => []]);
    [$thirdOriginal, $thirdConversion] = array_column(MediaManifest::for($thirdDisk), 'key');
    Storage::disk(PURGE_SRC)->put($thirdOriginal, 'abc');
    Storage::disk(PURGE_DST)->put($thirdOriginal, 'abc');
    Storage::disk(PURGE_SRC)->put($thirdConversion, 'abc');

    // Avatar rows share one directory; a neighbour object without a row survives.
    $avatar = purgeSourceMedia([
        'collection_name' => 'avatar', 'name' => 'me', 'file_name' => 'me.jpg',
        'generated_conversions' => [], 'responsive_images' => [],
    ]);
    [$avatarKey] = purgeSourceSeed($avatar);
    $neighbour = dirname($avatarKey).'/neighbour.jpg';
    Storage::disk(PURGE_SRC)->put($neighbour, 'abc');
    Storage::disk(PURGE_SRC)->put('unrelated/readme.txt', 'abc');

    $report = (new PurgeSourceAction)->execute(PURGE_SRC, PURGE_DST, false);

    $gone = [...$verified, ...$trashed, $mismatchOriginal, $mismatchResponsive, $thirdOriginal, $avatarKey];

    expect($report)->toBeInstanceOf(PurgeReport::class)
        ->and($report->deleted)->toBe(count($gone))
        ->and($report->kept)->toBe(2)
        ->and($report->keptKeys)->toBe([$mismatchConversion, $missingOnTarget])
        ->and(Storage::disk(PURGE_SRC)->allFiles())->toEqualCanonicalizing([
            $mismatchConversion, $missingOnTarget, $thirdConversion, $neighbour, 'unrelated/readme.txt',
        ])
        ->and(purgeSourceAllPresent(PURGE_DST, $gone))->toBeTrue();
});

it('keeps a source key whose target copy has the same size but different bytes', function (): void {
    purgeSourceVerified();
    [$original, $conversion, $responsive] = purgeSourceSeed(purgeSourceMedia());
    Storage::disk(PURGE_DST)->put($conversion, 'xyz');

    $report = (new PurgeSourceAction)->execute(PURGE_SRC, PURGE_DST, false);

    expect($report->deleted)->toBe(2)
        ->and($report->keptKeys)->toBe([$conversion])
        ->and(Storage::disk(PURGE_SRC)->allFiles())->toBe([$conversion]);
});

it('stops deleting once a run is created mid-purge, e.g. a rollback', function (): void {
    purgeSourceVerified();
    $first = purgeSourceSeed(purgeSourceMedia(['generated_conversions' => [], 'responsive_images' => []]));
    $second = purgeSourceSeed(purgeSourceMedia(['generated_conversions' => [], 'responsive_images' => []]));

    $hook = PurgeSourceDeleteHook::over(PURGE_SRC);
    $hook->afterDelete = function () use ($hook): void {
        $hook->afterDelete = null;
        purgeSourceRun(StorageMigrationRun::MODE_MIGRATE, StorageMigrationRun::STATUS_RUNNING, null, PURGE_DST, PURGE_SRC);
    };

    expect(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(Storage::disk(PURGE_SRC)->exists($first[0]))->toBeFalse()
        ->and(purgeSourceAllPresent(PURGE_SRC, $second))->toBeTrue();
});

it('rechecks the run baseline before every delete, also within one row', function (): void {
    purgeSourceVerified();
    // Original + conversion + responsive image: three deletes for one row.
    $keys = purgeSourceSeed(purgeSourceMedia());

    $hook = PurgeSourceDeleteHook::over(PURGE_SRC);
    $hook->afterDelete = function () use ($hook): void {
        $hook->afterDelete = null;
        purgeSourceRun(StorageMigrationRun::MODE_MIGRATE, StorageMigrationRun::STATUS_RUNNING, null, PURGE_DST, PURGE_SRC);
    };

    expect($keys)->toHaveCount(3)
        ->and(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(Storage::disk(PURGE_SRC)->exists($keys[0]))->toBeFalse()
        ->and(purgeSourceAllPresent(PURGE_SRC, array_slice($keys, 1)))->toBeTrue();
});

it('deletes nothing while a migration begin() holds the run lock', function (): void {
    purgeSourceVerified();
    $keys = purgeSourceSeed(purgeSourceMedia());
    Sleep::fake(syncWithCarbon: true);
    Cache::lock(StorageMigrationRunner::BEGIN_LOCK_KEY, 60)->get();

    expect(purgeSourceRefusal()?->reason)->toBe('purge_precondition')
        ->and(purgeSourceAllPresent(PURGE_SRC, $keys))->toBeTrue();
});

it('keeps a key whose delete fails', function (): void {
    purgeSourceVerified();
    $media = purgeSourceMedia(['generated_conversions' => [], 'responsive_images' => []]);
    [$key] = purgeSourceSeed($media, [PURGE_DST]);

    $source = Mockery::mock(FilesystemAdapter::class);
    $source->shouldReceive('put')->andReturn(true);
    $source->shouldReceive('fileExists')->with($key)->andReturn(true);
    $source->shouldReceive('size')->with($key)->andReturn(3);
    $source->shouldReceive('readStream')->with($key)->andReturnUsing(fn () => fopen('data://text/plain,abc', 'rb'));
    $source->shouldReceive('delete')->andReturnUsing(fn (string $k): bool => str_starts_with($k, '.sk-purge-probe-'));
    Storage::set(PURGE_SRC, $source);

    $report = (new PurgeSourceAction)->execute(PURGE_SRC, PURGE_DST, false);

    expect($report->deleted)->toBe(0)
        ->and($report->kept)->toBe(1)
        ->and($report->keptKeys)->toBe([$key]);
});

it('accepts a verify finishing in the same second as the migrate, and a rerun finds nothing left', function (): void {
    purgeSourceRun('migrate', 'completed', '2026-12-13 10:00:00');
    purgeSourceRun('verify', 'completed', '2026-12-13 10:00:00');
    $keys = purgeSourceSeed(purgeSourceMedia());

    $first = (new PurgeSourceAction)->execute(PURGE_SRC, PURGE_DST, false);
    $rerun = (new PurgeSourceAction)->execute(PURGE_SRC, PURGE_DST, false);

    expect($first->deleted)->toBe(count($keys))
        ->and([$rerun->deleted, $rerun->kept, $rerun->keptKeys])->toBe([0, 0, []])
        ->and(Storage::disk(PURGE_SRC)->allFiles())->toBe([]);
});

it('deletes nothing in a dry run and reports what would go', function (): void {
    purgeSourceVerified();
    $keys = purgeSourceSeed(purgeSourceMedia());
    [$original] = $keys;
    Storage::disk(PURGE_DST)->put($original, 'abcd');

    $report = (new PurgeSourceAction)->execute(PURGE_SRC, PURGE_DST, true);

    expect($report->deleted)->toBe(count($keys) - 1)
        ->and($report->keptKeys)->toBe([$original])
        ->and(Storage::disk(PURGE_SRC)->allFiles())->toEqualCanonicalizing($keys);
});
