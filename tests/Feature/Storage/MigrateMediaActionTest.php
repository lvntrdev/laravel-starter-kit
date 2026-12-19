<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\Storage\Actions\MigrateMediaAction;
use Lvntr\StarterKit\Domain\Storage\Actions\VerifyMediaAction;
use Lvntr\StarterKit\Domain\Storage\Enums\MediaMigrationStatus;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/*
|--------------------------------------------------------------------------
| Per-row migrate / verify
|--------------------------------------------------------------------------
|
| A row is switched to the target only after every object it keeps on the
| source was read back from the target with identical SHA-256 and size,
| and only if the stored row did not change meanwhile.
|
*/

class StorageMigrateOwner extends Model implements HasMedia
{
    use InteractsWithMedia;

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb');
    }
}

/**
 * Target disk double over a Storage::fake disk: counts writes and can
 * corrupt them, refuse them, or run a side effect after them.
 */
class StorageMigrateTargetDouble extends FilesystemAdapter
{
    public int $writes = 0;

    public bool $refuseWrites = false;

    /** @var (Closure(string): string)|null */
    public ?Closure $mutate = null;

    public ?Closure $afterWrite = null;

    /** @var list<string> keys whose reads fail although the object is there */
    public array $unreadable = [];

    public static function over(string $disk): self
    {
        /** @var FilesystemAdapter $fake */
        $fake = Storage::disk($disk);
        $double = new self($fake->getDriver(), $fake->getAdapter(), $fake->getConfig());
        Storage::set($disk, $double);

        return $double;
    }

    public function readStream($path)
    {
        return in_array($path, $this->unreadable, true) ? null : parent::readStream($path);
    }

    public function writeStream($path, $resource, array $options = [])
    {
        $this->writes++;

        if ($this->refuseWrites) {
            throw new RuntimeException("Unexpected write of [{$path}].");
        }

        $result = $this->mutate === null
            ? parent::writeStream($path, $resource, $options)
            : $this->put($path, ($this->mutate)((string) stream_get_contents($resource)), $options);

        if ($this->afterWrite !== null) {
            ($this->afterWrite)();
        }

        return $result;
    }
}

beforeEach(function (): void {
    foreach (['sk_src', 'sk_dst', 'sk_other'] as $disk) {
        config()->set("filesystems.disks.{$disk}", ['driver' => 'local', 'root' => storage_path("app/{$disk}")]);
        Storage::fake($disk);
    }
});

/**
 * @param  array<string, mixed>  $attributes
 */
function storageMigrateMedia(array $attributes = []): TestMedia
{
    $media = new TestMedia;
    $media->forceFill(array_merge([
        'model_type' => StorageMigrateOwner::class,
        'model_id' => 1,
        'uuid' => (string) Str::uuid(),
        'collection_name' => 'files',
        'name' => 'photo',
        'file_name' => 'photo.jpg',
        'mime_type' => 'image/jpeg',
        'disk' => 'sk_src',
        'conversions_disk' => 'sk_src',
        'size' => 64,
        'manipulations' => [],
        'custom_properties' => [],
        'generated_conversions' => ['thumb' => true],
        'responsive_images' => ['media_library_original' => ['urls' => ['photo___media_library_original_10_5.jpg']]],
    ], $attributes));
    $media->save();

    return $media;
}

/**
 * Writes every manifest object of the row onto the disk the row names for
 * it; the original gets exactly `media.size` random bytes.
 *
 * @param  list<string>  $except  keys left out
 * @return array<string, string> key => bytes
 */
function storageMigrateSeed(TestMedia $media, array $except = []): array
{
    $written = [];

    foreach (MediaManifest::for($media) as $entry) {
        if (in_array($entry['key'], $except, true)) {
            continue;
        }

        $bytes = random_bytes($entry['role'] === 'original' ? (int) $media->size : 48);
        Storage::disk($entry['disk'])->put($entry['key'], $bytes);
        $written[$entry['key']] = $bytes;
    }

    return $written;
}

/**
 * @return object{disk: string, conversions_disk: string|null, updated_at: string|null, deleted_at: string|null}
 */
function storageMigrateRow(TestMedia $media): object
{
    /** @var object{disk: string, conversions_disk: string|null, updated_at: string|null, deleted_at: string|null} $row */
    $row = DB::table('media')->where('id', $media->id)->first();

    return $row;
}

function storageMigrateKey(TestMedia $media, string $role): string
{
    return collect(MediaManifest::for($media))->firstWhere('role', $role)['key'];
}

// ── Migrate ────────────────────────────────────────────────────────────────

it('copies the original, conversion and responsive image byte for byte and flips the row', function (): void {
    $media = storageMigrateMedia();
    $seeded = storageMigrateSeed($media);
    $updatedAt = storageMigrateRow($media)->updated_at;
    $modelEvents = 0;
    TestMedia::updating(function () use (&$modelEvents): void {
        $modelEvents++;
    });

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Migrated)
        ->and($outcome->mediaId)->toBe($media->id)
        ->and($outcome->key)->toBeNull()
        ->and($seeded)->toHaveCount(3);

    foreach ($seeded as $key => $bytes) {
        expect(Storage::disk('sk_dst')->get($key))->toBe($bytes)
            ->and(Storage::disk('sk_src')->get($key))->toBe($bytes); // source untouched
    }

    $row = storageMigrateRow($media);

    expect($row->disk)->toBe('sk_dst')
        ->and($row->conversions_disk)->toBe('sk_dst')
        ->and($row->updated_at)->toBe($updatedAt)
        ->and($modelEvents)->toBe(0);
});

it('matches null conversions_disk and updated_at null-safely when flipping', function (): void {
    $media = storageMigrateMedia(['conversions_disk' => null]);
    $seeded = storageMigrateSeed($media);
    DB::table('media')->where('id', $media->id)->update(['updated_at' => null]);

    $outcome = app(MigrateMediaAction::class)->execute($media->fresh(), 'sk_src', 'sk_dst');
    $row = storageMigrateRow($media);

    expect($outcome->status)->toBe(MediaMigrationStatus::Migrated)
        ->and($row->disk)->toBe('sk_dst')
        ->and($row->conversions_disk)->toBeNull() // conversions follow disk onto the target
        ->and(Storage::disk('sk_dst')->get(storageMigrateKey($media, 'conversion')))->toBe($seeded[storageMigrateKey($media, 'conversion')]);
});

it('keeps the row on the source when the target stores different bytes, and the next run does not overwrite them', function (): void {
    $media = storageMigrateMedia();
    $seeded = storageMigrateSeed($media);
    $original = storageMigrateKey($media, 'original');
    $fake = Storage::disk('sk_dst');

    $double = StorageMigrateTargetDouble::over('sk_dst');
    // Same length, one byte flipped: only the hash can catch it.
    $double->mutate = fn (string $bytes): string => chr(ord($bytes[0]) ^ 0xFF).substr($bytes, 1);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($outcome->key)->toBe($original)
        ->and($outcome->message)->toContain('SHA-256 different')
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src')
        ->and(storageMigrateRow($media)->conversions_disk)->toBe('sk_src');

    Storage::set('sk_dst', $fake);
    $leftover = Storage::disk('sk_dst')->get($original);
    $rerun = app(MigrateMediaAction::class)->execute($media->fresh(), 'sk_src', 'sk_dst');

    // The leftover has no owner row: it is reported, never written over.
    expect($rerun->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($rerun->key)->toBe($original)
        ->and($rerun->message)->toContain('no media row owns')
        ->and(Storage::disk('sk_dst')->get($original))->toBe($leftover)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src');

    Storage::disk('sk_dst')->delete($original);

    expect(app(MigrateMediaAction::class)->execute($media->fresh(), 'sk_src', 'sk_dst')->status)->toBe(MediaMigrationStatus::Migrated)
        ->and(Storage::disk('sk_dst')->get($original))->toBe($seeded[$original])
        ->and(storageMigrateRow($media)->disk)->toBe('sk_dst');
});

it('never writes over an unowned target object with different bytes', function (): void {
    $media = storageMigrateMedia();
    storageMigrateSeed($media);
    $original = storageMigrateKey($media, 'original');
    Storage::disk('sk_dst')->put($original, $stranger = random_bytes(64));

    $double = StorageMigrateTargetDouble::over('sk_dst');
    $double->refuseWrites = true;

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($outcome->key)->toBe($original)
        ->and($outcome->message)->toContain('no media row owns')
        ->and($outcome->message)->toContain('[sk_dst]')
        ->and($double->writes)->toBe(0)
        ->and(Storage::disk('sk_dst')->get($original))->toBe($stranger)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src')
        ->and(storageMigrateRow($media)->conversions_disk)->toBe('sk_src');
});

it('reports a missing source object and keeps the row on the source', function (): void {
    $media = storageMigrateMedia();
    $conversion = storageMigrateKey($media, 'conversion');
    storageMigrateSeed($media, except: [$conversion]);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::MissingSource)
        ->and($outcome->key)->toBe($conversion)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src')
        ->and(storageMigrateRow($media)->conversions_disk)->toBe('sk_src');
});

it('treats an unreadable key the same on disks that throw', function (): void {
    Storage::fake('sk_src', ['throw' => true]);
    Storage::fake('sk_dst', ['throw' => true]);

    $complete = storageMigrateMedia();
    $seeded = storageMigrateSeed($complete);
    $incomplete = storageMigrateMedia();
    storageMigrateSeed($incomplete, except: [storageMigrateKey($incomplete, 'responsive')]);

    $migrated = app(MigrateMediaAction::class)->execute($complete, 'sk_src', 'sk_dst');
    $missing = app(MigrateMediaAction::class)->execute($incomplete, 'sk_src', 'sk_dst');

    expect($migrated->status)->toBe(MediaMigrationStatus::Migrated)
        ->and(Storage::disk('sk_dst')->get(storageMigrateKey($complete, 'responsive')))->toBe($seeded[storageMigrateKey($complete, 'responsive')])
        ->and($missing->status)->toBe(MediaMigrationStatus::MissingSource)
        ->and($missing->key)->toBe(storageMigrateKey($incomplete, 'responsive'))
        ->and(storageMigrateRow($incomplete)->disk)->toBe('sk_src');
});

it('reports an original whose size differs from media.size before writing anything', function (): void {
    $media = storageMigrateMedia();
    storageMigrateSeed($media);
    Storage::disk('sk_src')->put(storageMigrateKey($media, 'original'), 'short');
    $double = StorageMigrateTargetDouble::over('sk_dst');

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($outcome->key)->toBe(storageMigrateKey($media, 'original'))
        ->and($double->writes)->toBe(0)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src');
});

it('does not flip a row whose updated_at changed while it was being copied', function (): void {
    $media = storageMigrateMedia();
    storageMigrateSeed($media);

    $double = StorageMigrateTargetDouble::over('sk_dst');
    $double->afterWrite = fn () => DB::table('media')->where('id', $media->id)->update(['updated_at' => '2030-01-01 00:00:00']);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::ChangedConcurrently)
        ->and($double->writes)->toBe(3)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src')
        ->and(storageMigrateRow($media)->conversions_disk)->toBe('sk_src');
});

it('does not flip a row whose manifest grew within the same updated_at second', function (): void {
    $media = storageMigrateMedia(['generated_conversions' => [], 'responsive_images' => []]);
    storageMigrateSeed($media);
    $updatedAt = storageMigrateRow($media)->updated_at;

    // A conversion registered mid-copy without moving updated_at (same second).
    $double = StorageMigrateTargetDouble::over('sk_dst');
    $double->afterWrite = fn () => DB::table('media')->where('id', $media->id)
        ->update(['generated_conversions' => json_encode(['thumb' => true]), 'updated_at' => $updatedAt]);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::ChangedConcurrently)
        ->and($double->writes)->toBe(1)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src')
        ->and(storageMigrateRow($media)->conversions_disk)->toBe('sk_src');
});

it('refuses to overwrite a target key owned by another row of a shared-directory collection', function (): void {
    $shared = ['collection_name' => 'documents', 'name' => 'doc', 'file_name' => 'doc.pdf', 'generated_conversions' => [], 'responsive_images' => []];
    $owner = storageMigrateMedia([...$shared, 'disk' => 'sk_dst', 'conversions_disk' => 'sk_dst']);
    $ownerKey = storageMigrateKey($owner, 'original');
    $ownerBytes = storageMigrateSeed($owner)[$ownerKey];
    $media = storageMigrateMedia($shared);
    storageMigrateSeed($media);

    expect(storageMigrateKey($media, 'original'))->toBe($ownerKey);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($outcome->key)->toBe($ownerKey)
        ->and($outcome->message)->toContain("#{$owner->id}")
        ->and(Storage::disk('sk_dst')->get($ownerKey))->toBe($ownerBytes)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src');
});

it('does not point a row at a target key another row owns, even with identical bytes', function (): void {
    $shared = ['collection_name' => 'documents', 'name' => 'doc', 'file_name' => 'doc.pdf', 'generated_conversions' => [], 'responsive_images' => []];
    $owner = storageMigrateMedia([...$shared, 'disk' => 'sk_dst', 'conversions_disk' => 'sk_dst']);
    $ownerKey = storageMigrateKey($owner, 'original');
    $ownerBytes = storageMigrateSeed($owner)[$ownerKey];
    $media = storageMigrateMedia($shared);
    Storage::disk('sk_src')->put(storageMigrateKey($media, 'original'), $ownerBytes);

    expect(storageMigrateKey($media, 'original'))->toBe($ownerKey);

    $double = StorageMigrateTargetDouble::over('sk_dst');
    $double->refuseWrites = true;

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($outcome->key)->toBe($ownerKey)
        ->and($outcome->message)->toContain("media row #{$owner->id}")
        ->and($double->writes)->toBe(0)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src');

    // Deleting the owner (and its object, as the media observer would) must
    // not take this row's file with it: the row still reads from the source.
    $owner->forceDelete();
    Storage::disk('sk_dst')->delete($ownerKey);

    expect(DB::table('media')->where('id', $owner->id)->exists())->toBeFalse()
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src')
        ->and(Storage::disk('sk_src')->get(storageMigrateKey($media, 'original')))->toBe($ownerBytes);
});

it('refuses to overwrite a target key across collection and model-type spellings that share its directory', function (array $neighbour): void {
    $shared = ['name' => 'doc', 'file_name' => 'doc.pdf', 'generated_conversions' => [], 'responsive_images' => []];
    $owner = storageMigrateMedia([...$shared, 'collection_name' => 'documents/contracts', ...$neighbour, 'disk' => 'sk_dst', 'conversions_disk' => 'sk_dst']);
    $ownerKey = storageMigrateKey($owner, 'original');
    $ownerBytes = storageMigrateSeed($owner)[$ownerKey];
    $media = storageMigrateMedia([...$shared, 'collection_name' => 'documents.contracts']);
    storageMigrateSeed($media);

    expect(storageMigrateKey($media, 'original'))->toBe($ownerKey);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($outcome->message)->toContain("#{$owner->id}")
        ->and(Storage::disk('sk_dst')->get($ownerKey))->toBe($ownerBytes)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src');
})->with([
    'dots vs slashes' => [[]],
    'another namespace, other casing' => [['model_type' => 'Legacy\\Models\\STORAGEMIGRATEOWNER']],
]);

it('fails without writing when the target key exists but cannot be read', function (): void {
    $shared = ['collection_name' => 'documents', 'name' => 'doc', 'file_name' => 'doc.pdf', 'generated_conversions' => [], 'responsive_images' => []];
    $owner = storageMigrateMedia([...$shared, 'disk' => 'sk_dst', 'conversions_disk' => 'sk_dst']);
    $ownerKey = storageMigrateKey($owner, 'original');
    $ownerBytes = storageMigrateSeed($owner)[$ownerKey];
    $media = storageMigrateMedia($shared);
    storageMigrateSeed($media);

    $double = StorageMigrateTargetDouble::over('sk_dst');
    $double->unreadable = [$ownerKey];

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Failed)
        ->and($outcome->key)->toBe($ownerKey)
        ->and($outcome->message)->toContain('could not be read')
        ->and($double->writes)->toBe(0)
        ->and(Storage::disk('sk_dst')->get($ownerKey))->toBe($ownerBytes)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src');
});

it('migrates a soft-deleted row', function (): void {
    $media = storageMigrateMedia();
    $media->delete();
    $seeded = storageMigrateSeed($media);
    $trashed = TestMedia::withTrashed()->findOrFail($media->id);

    expect($trashed->trashed())->toBeTrue();

    $outcome = app(MigrateMediaAction::class)->execute($trashed, 'sk_src', 'sk_dst');
    $row = storageMigrateRow($media);

    expect($outcome->status)->toBe(MediaMigrationStatus::Migrated)
        ->and($row->disk)->toBe('sk_dst')
        ->and($row->deleted_at)->not->toBeNull()
        ->and(Storage::disk('sk_dst')->get(storageMigrateKey($media, 'original')))->toBe($seeded[storageMigrateKey($media, 'original')]);
});

// Resume guard: unowned objects with identical bytes are this row's own
// earlier copy and must still migrate.
it('resumes onto unowned identical objects already on the target, writing nothing and only flipping the row', function (): void {
    $media = storageMigrateMedia();

    foreach (storageMigrateSeed($media) as $key => $bytes) {
        Storage::disk('sk_dst')->put($key, $bytes);
    }

    $double = StorageMigrateTargetDouble::over('sk_dst');
    $double->refuseWrites = true;

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Migrated)
        ->and($double->writes)->toBe(0)
        ->and(storageMigrateRow($media)->disk)->toBe('sk_dst')
        ->and(storageMigrateRow($media)->conversions_disk)->toBe('sk_dst');
});

it('flips only conversions_disk when only the conversions live on the source', function (): void {
    $media = storageMigrateMedia(['disk' => 'sk_other']);
    storageMigrateSeed($media);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');
    $row = storageMigrateRow($media);

    $expected = [storageMigrateKey($media, 'conversion'), storageMigrateKey($media, 'responsive')];
    sort($expected);
    $copied = Storage::disk('sk_dst')->allFiles();
    sort($copied);

    expect($outcome->status)->toBe(MediaMigrationStatus::Migrated)
        ->and($row->disk)->toBe('sk_other')
        ->and($row->conversions_disk)->toBe('sk_dst')
        ->and($copied)->toBe($expected);
});

it('flips a conversions_disk that names the source even without a generated conversion', function (): void {
    $media = storageMigrateMedia(['disk' => 'sk_other', 'generated_conversions' => [], 'responsive_images' => []]);
    storageMigrateSeed($media);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Migrated)
        ->and(storageMigrateRow($media)->conversions_disk)->toBe('sk_dst')
        ->and(Storage::disk('sk_dst')->allFiles())->toBe([]);
});

it('skips a row with nothing on the source', function (array $attributes): void {
    $media = storageMigrateMedia($attributes);
    storageMigrateSeed($media);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Skipped)
        ->and(Storage::disk('sk_dst')->allFiles())->toBe([])
        ->and(storageMigrateRow($media)->disk)->toBe($attributes['disk']);
})->with([
    'both columns elsewhere' => [['disk' => 'sk_other', 'conversions_disk' => 'sk_other']],
    'conversions follow an elsewhere disk' => [['disk' => 'sk_other', 'conversions_disk' => null]],
]);

it('fails without touching the row when an object cannot be resolved or written', function (Closure $arrange, ?string $message): void {
    $media = storageMigrateMedia();
    storageMigrateSeed($media);
    $media = $arrange($media);

    $outcome = app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::Failed)
        ->and($outcome->message)->not->toBeEmpty()
        ->and(storageMigrateRow($media)->disk)->toBe('sk_src');

    if ($message !== null) {
        expect($outcome->message)->toContain($message);
    }
})->with([
    'unregistered generated conversion' => [function (TestMedia $media): TestMedia {
        DB::table('media')->where('id', $media->id)->update(['generated_conversions' => json_encode(['retired' => true])]);

        return $media->fresh();
    }, null],
    'target write returns false' => [function (TestMedia $media): TestMedia {
        $double = Mockery::mock(FilesystemAdapter::class);
        $double->shouldReceive('readStream')->andReturn(null);
        $double->shouldReceive('exists')->andReturn(false);
        $double->shouldReceive('writeStream')->andReturn(false);
        Storage::set('sk_dst', $double);

        return $media;
    }, 'Could not write'],
]);

// ── Verify ─────────────────────────────────────────────────────────────────

it('verifies a migrated row and detects a deleted or resized target object', function (): void {
    $media = storageMigrateMedia();
    storageMigrateSeed($media);
    app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');
    $migrated = $media->fresh();
    $verify = app(VerifyMediaAction::class);

    expect($verify->execute($migrated, 'sk_dst')->status)->toBe(MediaMigrationStatus::Verified);

    $conversion = storageMigrateKey($migrated, 'conversion');
    Storage::disk('sk_dst')->delete($conversion);
    $missing = $verify->execute($migrated, 'sk_dst');

    expect($missing->status)->toBe(MediaMigrationStatus::MissingSource)
        ->and($missing->key)->toBe($conversion);

    Storage::disk('sk_dst')->put($conversion, 'back');
    Storage::disk('sk_dst')->put(storageMigrateKey($migrated, 'original'), 'resized');
    $resized = $verify->execute($migrated, 'sk_dst');

    expect($resized->status)->toBe(MediaMigrationStatus::Mismatch)
        ->and($resized->key)->toBe(storageMigrateKey($migrated, 'original'));
});

it('does not accept a directory standing at a derivative key', function (): void {
    $media = storageMigrateMedia();
    storageMigrateSeed($media);
    app(MigrateMediaAction::class)->execute($media, 'sk_src', 'sk_dst');
    $migrated = $media->fresh();

    $conversion = storageMigrateKey($migrated, 'conversion');
    Storage::disk('sk_dst')->delete($conversion);
    Storage::disk('sk_dst')->makeDirectory($conversion);

    $outcome = app(VerifyMediaAction::class)->execute($migrated, 'sk_dst');

    expect($outcome->status)->toBe(MediaMigrationStatus::MissingSource)
        ->and($outcome->key)->toBe($conversion);
});

it('skips verifying a row that does not point at the disk', function (): void {
    $media = storageMigrateMedia();

    expect(app(VerifyMediaAction::class)->execute($media, 'sk_dst')->status)->toBe(MediaMigrationStatus::Skipped);
});
