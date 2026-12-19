<?php

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FilesystemOperator;
use Lvntr\StarterKit\Domain\Storage\Actions\StorageMigrationPreflight;
use Lvntr\StarterKit\Domain\Storage\Enums\MediaMigrationStatus;
use Lvntr\StarterKit\Domain\Storage\Exceptions\StorageMigrationException;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;
use Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateStorageSettingsRequest;
use Lvntr\StarterKit\Support\MediaPathGenerator;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Exceptions\InvalidConversion;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/*
|--------------------------------------------------------------------------
| Storage migration engine contracts
|--------------------------------------------------------------------------
|
| The manifest decides which objects a row owns: a key it misses is a file
| left behind while the row is switched to the target. Preflight refuses a
| migration before any row is touched.
|
*/

class StorageContractsOwner extends Model implements HasMedia
{
    use InteractsWithMedia;

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb');
    }
}

beforeEach(function (): void {
    config()->set('filesystems.disks.sk_src', ['driver' => 'local', 'root' => storage_path('app/sk_src')]);
    config()->set('filesystems.disks.sk_dst', ['driver' => 'local', 'root' => storage_path('app/sk_dst')]);
    config()->set('filesystems.disks.sk_pub', ['driver' => 'local', 'root' => storage_path('app/sk_pub'), 'visibility' => 'public']);

    Storage::fake('sk_src');
    Storage::fake('sk_dst');
    Storage::fake('sk_pub');
});

/**
 * @param  array<string, mixed>  $attributes
 */
function storageContractsMedia(array $attributes = []): TestMedia
{
    $media = new TestMedia;
    $media->forceFill(array_merge([
        'model_type' => StorageContractsOwner::class,
        'model_id' => 1,
        'uuid' => (string) Str::uuid(),
        'collection_name' => 'files',
        'name' => 'photo',
        'file_name' => 'photo.jpg',
        'mime_type' => 'image/jpeg',
        'disk' => 'sk_src',
        'conversions_disk' => 'sk_src',
        'size' => 3,
        'manipulations' => [],
        'custom_properties' => [],
        'generated_conversions' => [],
        'responsive_images' => [],
    ], $attributes));
    $media->save();

    return $media;
}

// ── Manifest ───────────────────────────────────────────────────────────────

it('lists the original, generated conversions and responsive images of a files media', function (): void {
    expect(config('media-library.path_generator'))->toBe(MediaPathGenerator::class);

    $media = storageContractsMedia([
        'conversions_disk' => 'sk_dst',
        'generated_conversions' => ['thumb' => true, 'preview' => false],
        'responsive_images' => [
            'media_library_original' => [
                'urls' => ['photo___media_library_original_100_50.jpg', 'photo___media_library_original_50_25.jpg'],
                'base64svg' => 'data:image/svg+xml;base64,AAAA',
            ],
            'thumb' => ['urls' => ['photo___thumb_20_10.jpg']],
        ],
    ]);

    $base = "storagecontractsowner/1/files/{$media->uuid}";

    expect(MediaManifest::for($media))->toBe([
        ['key' => "{$base}/photo.jpg", 'role' => 'original', 'disk' => 'sk_src'],
        ['key' => "{$base}/conversions/photo-thumb.jpg", 'role' => 'conversion', 'disk' => 'sk_dst'],
        ['key' => "{$base}/responsive-images/photo___media_library_original_100_50.jpg", 'role' => 'responsive', 'disk' => 'sk_dst'],
        ['key' => "{$base}/responsive-images/photo___media_library_original_50_25.jpg", 'role' => 'responsive', 'disk' => 'sk_dst'],
        ['key' => "{$base}/responsive-images/photo___thumb_20_10.jpg", 'role' => 'responsive', 'disk' => 'sk_dst'],
    ]);
});

it('lists only its own keys for a collection that shares a directory across rows', function (): void {
    $attributes = fn (string $stem): array => [
        'collection_name' => 'avatar',
        'name' => $stem,
        'file_name' => "{$stem}.jpg",
        'generated_conversions' => ['thumb' => true],
        'responsive_images' => ['media_library_original' => ['urls' => ["{$stem}___media_library_original_10_10.jpg"]]],
    ];

    $first = storageContractsMedia($attributes('first'));
    $second = storageContractsMedia($attributes('second'));

    $firstKeys = array_column(MediaManifest::for($first), 'key');
    $secondKeys = array_column(MediaManifest::for($second), 'key');

    expect($firstKeys)->toBe([
        'storagecontractsowner/1/avatar/first.jpg',
        'storagecontractsowner/1/avatar/conversions/first-thumb.jpg',
        'storagecontractsowner/1/avatar/responsive-images/first___media_library_original_10_10.jpg',
    ])
        ->and($secondKeys)->toHaveCount(3)
        ->and(array_intersect($firstKeys, $secondKeys))->toBe([]);
});

it('puts conversions on the original disk when conversions_disk is null', function (): void {
    $media = storageContractsMedia(['conversions_disk' => null, 'generated_conversions' => ['thumb' => true]]);

    expect(array_column(MediaManifest::for($media), 'disk'))->toBe(['sk_src', 'sk_src']);
});

it('fails loudly instead of skipping a generated conversion the model no longer registers', function (): void {
    $media = storageContractsMedia(['generated_conversions' => ['retired' => true]]);

    MediaManifest::for($media);
})->throws(InvalidConversion::class);

// ── Preflight ──────────────────────────────────────────────────────────────

function storageContractsRefusal(string $from, string $to): ?StorageMigrationException
{
    try {
        StorageMigrationPreflight::check($from, $to);
    } catch (StorageMigrationException $e) {
        return $e;
    }

    return null;
}

it('passes and removes its probe object when both disks are usable', function (): void {
    $media = storageContractsMedia();
    Storage::disk('sk_src')->put($media->getPathRelativeToRoot(), 'abc');

    StorageMigrationPreflight::check('sk_src', 'sk_dst');

    expect(Storage::disk('sk_dst')->allFiles())->toBe([])
        ->and(Storage::disk('sk_dst')->allDirectories())->toBe([]);
});

it('passes the source check when no row lives on the source', function (): void {
    expect(storageContractsRefusal('sk_src', 'sk_dst'))->toBeNull();
});

it('refuses the same disk', function (): void {
    expect(storageContractsRefusal('sk_src', 'sk_src')?->reason)->toBe('same_disk');
});

it('refuses a disk missing from the filesystem config', function (string $from, string $to): void {
    $refusal = storageContractsRefusal($from, $to);

    expect($refusal?->reason)->toBe('unknown_disk')
        ->and($refusal?->getMessage())->toBe(__('sk-storage.reason.unknown_disk'));
})->with([
    'unknown source' => ['nope', 'sk_dst'],
    'unknown target' => ['sk_src', 'nope'],
]);

it('refuses moving a non-public source onto a public disk', function (): void {
    expect(storageContractsRefusal('sk_src', 'sk_pub')?->reason)->toBe('visibility_mismatch')
        ->and(storageContractsRefusal('sk_pub', 'sk_dst'))->toBeNull();
});

it('refuses a scoped target that inherits public visibility from its parent', function (): void {
    config()->set('filesystems.disks.sk_scoped_pub', ['driver' => 'scoped', 'disk' => 'sk_pub', 'prefix' => 'tenant']);
    config()->set('filesystems.disks.sk_scoped_private', ['driver' => 'scoped', 'disk' => 'sk_pub', 'prefix' => 'tenant', 'visibility' => 'private']);
    config()->set('filesystems.disks.sk_scoped_broken', ['driver' => 'scoped', 'disk' => 'nope', 'prefix' => 'tenant']);

    expect(storageContractsRefusal('sk_src', 'sk_scoped_pub')?->reason)->toBe('visibility_mismatch')
        // An own override wins over the parent; whatever stops it then, it is not visibility.
        ->and(storageContractsRefusal('sk_src', 'sk_scoped_private')?->reason)->not->toBe('visibility_mismatch')
        ->and(storageContractsRefusal('sk_src', 'sk_scoped_broken')?->reason)->toBe('unknown_disk');
});

it('refuses a target whose adapter cannot even be built as a probe failure', function (): void {
    config()->set('filesystems.disks.sk_broken', ['driver' => 'sk-no-such-driver']);

    $refusal = storageContractsRefusal('sk_src', 'sk_broken');

    expect($refusal?->reason)->toBe('target_probe_failed')
        ->and($refusal?->getPrevious())->toBeInstanceOf(InvalidArgumentException::class);
});

it('leaves orphaned rows on a healthy source to the per-row outcome', function (): void {
    storageContractsMedia(); // row points at an object that does not exist

    expect(storageContractsRefusal('sk_src', 'sk_dst'))->toBeNull();
});

function storageContractsUnreadableSource(callable $listing): void
{
    storageContractsMedia();

    $driver = Mockery::mock(FilesystemOperator::class);
    $listing($driver->shouldReceive('listContents')->with('', false));

    $source = Mockery::mock(FilesystemAdapter::class);
    $source->shouldReceive('readStream')->andThrow(new RuntimeException('403 Forbidden'));
    $source->shouldReceive('getDriver')->andReturn($driver);
    Storage::set('sk_src', $source);
}

it('refuses a source that can neither be read nor listed', function (): void {
    storageContractsUnreadableSource(fn ($expectation) => $expectation->andThrow(new RuntimeException('list denied')));

    $refusal = storageContractsRefusal('sk_src', 'sk_dst');

    expect($refusal?->reason)->toBe('source_unreadable')
        ->and($refusal?->getPrevious()?->getMessage())->toBe('list denied');
});

it('accepts a source whose sampled reads fail but whose listing works', function (): void {
    storageContractsUnreadableSource(fn ($expectation) => $expectation->andReturn(new DirectoryListing([])));

    expect(storageContractsRefusal('sk_src', 'sk_dst'))->toBeNull();
});

it('refuses a target that cannot complete the probe and still deletes the probe key', function (callable $arrange): void {
    $target = Mockery::mock(Filesystem::class);
    $arrange($target);
    $target->shouldReceive('delete')
        ->once()
        ->with(Mockery::on(fn (string $key): bool => str_starts_with($key, '.sk-storage-probe-')))
        ->andReturn(true);
    Storage::set('sk_dst', $target);

    expect(storageContractsRefusal('sk_src', 'sk_dst')?->reason)->toBe('target_probe_failed');
})->with([
    'write throws' => [fn ($t) => $t->shouldReceive('put')->andThrow(new RuntimeException('denied'))],
    'write returns false' => [fn ($t) => $t->shouldReceive('put')->andReturn(false)],
    'read back differs' => [function ($t): void {
        $t->shouldReceive('put')->andReturn(true);
        $t->shouldReceive('get')->andReturn('something else');
    }],
]);

it('refuses a target that cannot delete the probe key', function (): void {
    $stored = null;
    $target = Mockery::mock(Filesystem::class);
    $target->shouldReceive('put')->andReturnUsing(function (string $key, string $payload) use (&$stored): bool {
        $stored = $payload;

        return true;
    });
    $target->shouldReceive('get')->andReturnUsing(fn () => $stored);
    $target->shouldReceive('delete')->andReturn(false);
    Storage::set('sk_dst', $target);

    expect(storageContractsRefusal('sk_src', 'sk_dst')?->reason)->toBe('target_probe_failed');
});

// ── Disk list ──────────────────────────────────────────────────────────────

it('keeps the settings request on the kit disk list', function (string $disk, bool $passes): void {
    // Activation also requires a configured disk; configure them all so only
    // list membership decides here.
    foreach (StorageDisks::KIT as $kitDisk) {
        config()->set("filesystems.disks.{$kitDisk}", ['driver' => 's3', 'bucket' => 'media', 'key' => 'key']);
    }

    $validator = validator(['media_disk' => $disk], (new UpdateStorageSettingsRequest)->rules());

    expect($validator->passes())->toBe($passes);
})->with([
    'local' => ['local', true],
    'do' => ['do', true],
    's3' => ['s3', true],
    'hetzner' => ['hetzner', true],
    'r2' => ['r2', true],
    'public' => ['public', false],
    'ftp' => ['ftp', false],
]);

it('treats an S3 disk as configured only with a bucket, key and secret', function (): void {
    config()->set('filesystems.disks.sk_s3', ['driver' => 's3', 'bucket' => 'media', 'key' => '']);

    expect(StorageDisks::isConfigured('sk_s3'))->toBeFalse();

    config()->set('filesystems.disks.sk_s3.key', 'AKIA');

    expect(StorageDisks::isConfigured('sk_s3'))->toBeFalse();

    config()->set('filesystems.disks.sk_s3.secret', 'secret');

    expect(StorageDisks::isConfigured('sk_s3'))->toBeTrue()
        ->and(StorageDisks::isConfigured('sk_src'))->toBeTrue()
        ->and(StorageDisks::isConfigured('nope'))->toBeFalse()
        ->and(StorageDisks::KIT)->toBe(['local', 'do', 's3', 'hetzner', 'r2']);
});

// ── Lang group ─────────────────────────────────────────────────────────────

it('translates every reason, row status and run status in en and tr', function (string $locale): void {
    $reasons = array_values((new ReflectionClass(StorageMigrationException::class))->getConstants());
    $runStatuses = array_values(array_filter(
        (new ReflectionClass(StorageMigrationRun::class))->getConstants(),
        fn (mixed $value, string $name): bool => str_starts_with($name, 'STATUS_'),
        ARRAY_FILTER_USE_BOTH,
    ));

    $keys = [
        ...array_map(fn (string $r): string => "sk-storage.reason.{$r}", [...$reasons, 'queue_sync']),
        ...array_map(fn (MediaMigrationStatus $s): string => "sk-storage.status.{$s->value}", MediaMigrationStatus::cases()),
        ...array_map(fn (string $s): string => "sk-storage.run_status.{$s}", $runStatuses),
    ];

    expect($reasons)->toHaveCount(7)->and($runStatuses)->toHaveCount(5);

    foreach ($keys as $key) {
        expect(Lang::has($key, $locale, false))->toBeTrue("{$locale}: {$key}");
    }
})->with(['en', 'tr']);
