<?php

use App\Models\Setting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\Storage\Models\StorageMigrationRun;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;
use Lvntr\StarterKit\Domain\Storage\Support\RcloneTransfer;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Lvntr\StarterKit\Tests\Stubs\TestSetting;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| rclone as the bulk copier of a storage migration
|--------------------------------------------------------------------------
|
| rclone only accelerates: whatever it claims or fails at, a row is switched
| to the target only when the right bytes are where the app reads them. The
| last test runs the real binary against its own S3 server and is skipped
| where rclone is not installed.
|
*/

// SettingService writes through the consumer's App\Models\Setting.
if (! class_exists(Setting::class)) {
    class_alias(TestSetting::class, Setting::class);
}

class RcloneTransferOwner extends Model implements HasMedia
{
    use InteractsWithMedia;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rcloneS3Disk(string $bucket, array $overrides = []): array
{
    return [
        'driver' => 's3',
        'key' => 'test-access-key',
        'secret' => 'test-secret-key',
        'region' => 'us-east-1',
        'bucket' => $bucket,
        'endpoint' => 'http://127.0.0.1:1',
        'use_path_style_endpoint' => true,
        'visibility' => 'private',
        ...$overrides,
    ];
}

function rcloneMedia(string $disk, string $fileName, string $bytes, string $collection = 'files'): TestMedia
{
    $media = new TestMedia;
    $media->forceFill([
        'model_type' => RcloneTransferOwner::class,
        'model_id' => 1,
        'uuid' => (string) Str::uuid(),
        'collection_name' => $collection,
        'name' => 'doc',
        'file_name' => $fileName,
        'mime_type' => 'application/octet-stream',
        'disk' => $disk,
        'conversions_disk' => $disk,
        'size' => strlen($bytes),
        'manipulations' => [],
        'custom_properties' => [],
        'generated_conversions' => [],
        'responsive_images' => [],
    ])->save();

    Storage::disk($disk)->put($media->getPathRelativeToRoot(), $bytes);

    return $media;
}

/** A stand-in rclone: a shell script that gets the real arguments and stdin. */
function rcloneFakeBinary(string $body): void
{
    $path = storage_path('framework/rclone-fake-'.Str::random(8));
    file_put_contents($path, "#!/bin/sh\n{$body}\n");
    chmod($path, 0755);
    config()->set('starter-kit.storage_migration.rclone', $path);
}

function rcloneMigrate(): StorageMigrationRun
{
    $runner = app(StorageMigrationRunner::class);
    $run = $runner->begin(StorageMigrationRun::MODE_MIGRATE, 'rc_src', 'rc_dst', null);

    while (! $runner->runChunk($run)) {
    }

    return $run->refresh();
}

afterEach(function (): void {
    array_map(unlink(...), glob(storage_path('framework/rclone-fake-*')) ?: []);
});

// ── Remote mapping ─────────────────────────────────────────────────────────

it('addresses the same location as the disk and keeps its ACL no wider', function (): void {
    config()->set('filesystems.disks.rc', rcloneS3Disk('bkt', ['root' => 'app/', 'endpoint' => 'https://fra1.digitaloceanspaces.com']));
    config()->set('filesystems.disks.rc_scoped', ['driver' => 'scoped', 'disk' => 'rc', 'prefix' => 'tenant', 'visibility' => 'public']);
    config()->set('filesystems.disks.rc_local', ['driver' => 'local', 'root' => '/srv/files']);

    $plain = RcloneTransfer::remote('SKDST', 'rc');
    $scoped = RcloneTransfer::remote('SKDST', 'rc_scoped');

    expect($plain['path'])->toBe('skdst:bkt/app/')
        ->and($plain['env'])->toMatchArray([
            'RCLONE_CONFIG_SKDST_PROVIDER' => 'DigitalOcean',
            'RCLONE_CONFIG_SKDST_ACL' => 'private',
            'RCLONE_CONFIG_SKDST_NO_CHECK_BUCKET' => 'true',
        ])
        ->and($scoped['path'])->toBe('skdst:bkt/app/tenant/')
        ->and($scoped['env']['RCLONE_CONFIG_SKDST_ACL'])->toBe('public-read')
        ->and(RcloneTransfer::remote('SKSRC', 'rc_local')['path'])->toBe('sksrc:/srv/files/');
});

it('leaves disks it cannot represent, and local targets, to the built-in copy', function (): void {
    config()->set('starter-kit.storage_migration.rclone', '/bin/sh');
    config()->set('filesystems.disks.rc', rcloneS3Disk('bkt'));
    config()->set('filesystems.disks.rc_options', rcloneS3Disk('bkt', ['options' => ['ServerSideEncryption' => 'AES256']]));
    config()->set('filesystems.disks.rc_no_key', rcloneS3Disk('bkt', ['key' => null]));
    config()->set('filesystems.disks.rc_local', ['driver' => 'local', 'root' => '/srv/files']);

    expect(RcloneTransfer::supports('rc_local', 'rc'))->toBeTrue()
        ->and(RcloneTransfer::supports('rc', 'rc_local'))->toBeFalse()
        ->and(RcloneTransfer::supports('rc', 'rc_options'))->toBeFalse()
        ->and(RcloneTransfer::supports('rc_no_key', 'rc'))->toBeFalse();

    config()->set('starter-kit.storage_migration.rclone', false);

    expect(RcloneTransfer::supports('rc_local', 'rc'))->toBeFalse();
});

// ── Fail closed ────────────────────────────────────────────────────────────

it('does not trust a key rclone calls equal when the app cannot see it on the target', function (): void {
    foreach (['rc_src', 'rc_dst'] as $disk) {
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
    }
    rcloneFakeBinary('[ "$1" = lsf ] && sed "s/^/7;0123456789abcdef0123456789abcdef;/"; exit 0');
    $media = rcloneMedia('rc_src', 'doc.bin', 'payload');

    $run = rcloneMigrate();

    expect($run->status)->toBe(StorageMigrationRun::STATUS_COMPLETED)
        ->and($media->refresh()->disk)->toBe('rc_dst')
        ->and(Storage::disk('rc_dst')->get($media->getPathRelativeToRoot()))->toBe('payload');
});

it('accepts a proven key without copying it again', function (): void {
    foreach (['rc_src', 'rc_dst'] as $disk) {
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
    }
    // Only the fast path can call this equal: the built-in copy would hash
    // both sides and report a mismatch.
    rcloneFakeBinary('[ "$1" = lsf ] && sed "s/^/7;0123456789abcdef0123456789abcdef;/"; exit 0');
    $media = rcloneMedia('rc_src', 'doc.bin', 'payload');
    Storage::disk('rc_dst')->put($media->getPathRelativeToRoot(), 'PAYLOAD');

    expect(rcloneMigrate()->migrated)->toBe(1)
        ->and($media->refresh()->disk)->toBe('rc_dst')
        ->and(Storage::disk('rc_dst')->get($media->getPathRelativeToRoot()))->toBe('PAYLOAD');
});

it('does not accept an object that was already there by its size alone', function (): void {
    foreach (['rc_src', 'rc_dst'] as $disk) {
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
    }
    // Same size on both sides, but neither bucket has an MD5.
    rcloneFakeBinary('[ "$1" = lsf ] && sed "s/^/7;;/"; exit 0');
    $media = rcloneMedia('rc_src', 'doc.bin', 'payload');
    Storage::disk('rc_dst')->put($media->getPathRelativeToRoot(), 'PAYLOAD');

    expect(rcloneMigrate()->mismatched)->toBe(1)
        ->and($media->refresh()->disk)->toBe('rc_src');
});

it('accepts an object without an MD5 only when rclone reports uploading it', function (string $log, array $expected): void {
    foreach (['rc_src', 'rc_dst'] as $disk) {
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
    }
    Storage::disk('rc_dst')->put('a.bin', 'payload');
    // `copy` succeeds either way: a key another writer created in the
    // meantime is skipped without an error.
    rcloneFakeBinary('case "$1" in copy) echo \''.$log.'\' >&2;; lsf) sed "s/^/7;;/";; esac; exit 0');

    expect((new RcloneTransfer)->copy('rc_src', 'rc_dst', ['a.bin' => 7]))->toBe($expected);
})->with([
    'uploaded' => ['{"level":"info","msg":"Copied (new)","object":"a.bin"}', ['a.bin' => false]],
    'uploaded in parts' => ['{"level":"info","msg":"Multi-thread Copied (new)","object":"a.bin"}', ['a.bin' => false]],
    'skipped' => ['{"level":"info","msg":"There was nothing to transfer"}', []],
]);

it('hides the worker\'s own RCLONE_ settings from rclone', function (): void {
    config()->set('filesystems.disks.rc_src', rcloneS3Disk('rc_src'));
    config()->set('filesystems.disks.rc_dst', rcloneS3Disk('rc_dst'));
    $seen = storage_path('framework/rclone-fake-'.Str::random(8));
    rcloneFakeBinary("env | grep -o '^RCLONE_[A-Z_]*' > {$seen}; exit 1");
    $_ENV['RCLONE_NO_CHECK_DEST'] = 'true';

    try {
        (new RcloneTransfer)->copy('rc_src', 'rc_dst', ['a.bin' => null]);
    } finally {
        unset($_ENV['RCLONE_NO_CHECK_DEST']);
    }

    expect(file_get_contents($seen))->toContain('RCLONE_CONFIG_SKDST_TYPE')
        ->not->toContain('RCLONE_NO_CHECK_DEST');
});

it('never shares a proven key with another media row', function (string $neighbourDisk): void {
    foreach (['rc_src', 'rc_dst'] as $disk) {
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
    }
    // Everything is there and everything is equal.
    rcloneFakeBinary('[ "$1" = lsf ] && sed "s/^/7;0123456789abcdef0123456789abcdef;/"; exit 0');

    // Collections outside `files` share one directory per owner.
    $neighbour = rcloneMedia($neighbourDisk, 'same.bin', 'payload', 'avatar');
    $media = rcloneMedia('rc_src', 'same.bin', 'payload', 'avatar');
    expect($media->getPathRelativeToRoot())->toBe($neighbour->getPathRelativeToRoot());
    Storage::disk('rc_dst')->put($media->getPathRelativeToRoot(), 'payload');

    $run = rcloneMigrate();

    expect($run->mismatched)->toBe(1)
        ->and($run->report[0]['media_id'])->toBe($media->id)
        ->and($run->report[0]['message'])->toContain("#{$neighbour->id}")
        ->and($neighbour->refresh()->disk)->toBe('rc_dst')
        ->and($media->refresh()->disk)->toBe('rc_src');
})->with(['already on the target' => 'rc_dst', 'in the same batch' => 'rc_src']);

it('checks the owner of a fresh upload once another driver has moved rows on', function (): void {
    foreach (['rc_src', 'rc_dst'] as $disk) {
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
    }
    $marker = storage_path('framework/rclone-fake-'.Str::random(8));
    rcloneFakeBinary('case "$1" in copy) touch '.$marker.'; sed \'s/.*/{"level":"info","msg":"Copied (new)","object":"&"}/\' >&2;; lsf) sed "s/^/7;;/";; esac; exit 0');

    $first = rcloneMedia('rc_src', 'first.bin', 'payload', 'avatar');
    $second = rcloneMedia('rc_src', 'second.bin', 'payload', 'avatar');

    foreach ([$first, $second] as $media) {
        Storage::disk('rc_dst')->put($media->getPathRelativeToRoot(), 'payload');
    }

    // The other driver, right after rclone finished: the first row now sits
    // on the target under the second row's key.
    $done = false;
    StorageMigrationRun::retrieved(function (StorageMigrationRun $run) use (&$done, $marker, $first): void {
        if ($done || ! file_exists($marker)) {
            return;
        }

        $done = true;
        TestMedia::query()->whereKey($first->id)->update(['file_name' => 'second.bin', 'disk' => 'rc_dst', 'conversions_disk' => 'rc_dst']);
        StorageMigrationRun::query()->whereKey($run->id)->update(['cursor_media_id' => $first->id]);
        $run->cursor_media_id = $first->id;
    });

    $run = rcloneMigrate();

    expect($done)->toBeTrue()
        ->and($run->mismatched)->toBe(1)
        ->and($second->refresh()->disk)->toBe('rc_src');
});

it('falls back to the built-in copy when rclone fails, without logging or passing credentials', function (): void {
    foreach (['rc_src', 'rc_dst'] as $disk) {
        Storage::fake($disk);
        config()->set("filesystems.disks.{$disk}", rcloneS3Disk($disk));
    }
    Log::spy();
    rcloneFakeBinary('echo "args: $* key: $RCLONE_CONFIG_SKDST_SECRET_ACCESS_KEY" >&2; exit 7');
    $media = rcloneMedia('rc_src', 'doc.bin', 'payload');

    expect(rcloneMigrate()->status)->toBe(StorageMigrationRun::STATUS_COMPLETED)
        ->and($media->refresh()->disk)->toBe('rc_dst');

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context): bool => str_contains($context['output'], 'key: ***')
            && ! str_contains($context['output'], 'test-secret-key')
            && ! str_contains($context['output'], 'test-access-key'),
    )->once();
});

it('stops rclone at the time limit with an actionable message', function (): void {
    config()->set('filesystems.disks.rc_src', rcloneS3Disk('rc_src'));
    config()->set('filesystems.disks.rc_dst', rcloneS3Disk('rc_dst'));
    rcloneFakeBinary('exec sleep 20');

    expect(fn () => (new RcloneTransfer)->copy('rc_src', 'rc_dst', ['a.bin' => null], 1.0))
        ->toThrow(RuntimeException::class, 'sk:storage-migrate');
});

// ── The real binary ────────────────────────────────────────────────────────

it('migrates bucket to bucket with the real rclone and never overwrites the target', function (): void {
    $binary = RcloneTransfer::binary();

    if ($binary === null) {
        $this->markTestSkipped('rclone is not installed.');
    }

    $root = storage_path('framework/rclone-s3-'.Str::random(8));
    mkdir("{$root}/rc-src", 0755, true);
    mkdir("{$root}/rc-dst", 0755, true);

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $server = new Process([$binary, 'serve', 's3', '--config=', '--auth-key=test-access-key,test-secret-key', "--addr={$address}", $root]);
    $server->start();

    try {
        for ($i = 0; $i < 100 && ! ($up = @stream_socket_client("tcp://{$address}")); $i++) {
            usleep(50_000);
        }

        config()->set('filesystems.disks.rc_src', rcloneS3Disk('rc-src', ['endpoint' => "http://{$address}", 'root' => 'app']));
        config()->set('filesystems.disks.rc_dst', rcloneS3Disk('rc-dst', ['endpoint' => "http://{$address}", 'root' => 'tenant']));

        $plain = rcloneMedia('rc_src', 'doc.bin', 'payload');
        $unicode = rcloneMedia('rc_src', 'şema ü 1.bin', 'ünicode');
        $conflict = rcloneMedia('rc_src', 'conflict.bin', 'mine');
        $broken = rcloneMedia('rc_src', 'broken.bin', 'full size');
        Storage::disk('rc_dst')->put($conflict->getPathRelativeToRoot(), 'else');
        Storage::disk('rc_src')->put($broken->getPathRelativeToRoot(), 'cut');

        // Straight through rclone first: proves it, not the fallback, copies.
        $key = $unicode->getPathRelativeToRoot();
        expect((new RcloneTransfer)->copy('rc_src', 'rc_dst', [$key => null, $conflict->getPathRelativeToRoot() => 4, 'nope.bin' => null]))->toBe([$key => false])
            ->and((new RcloneTransfer)->copy('rc_src', 'rc_dst', [$key => 8]))->toBe([$key => true])
            ->and((new RcloneTransfer)->copy('rc_src', 'rc_dst', [$key => 5]))->toBe([])
            ->and(Storage::disk('rc_dst')->get($key))->toBe('ünicode');

        // Two rows on one key, nothing on the target yet: only one may move.
        $one = rcloneMedia('rc_src', 'shared.bin', 'shared', 'avatar');
        $two = rcloneMedia('rc_src', 'shared.bin', 'shared', 'avatar');

        // Local folder to bucket; the second call finds its own copy again.
        config()->set('filesystems.disks.rc_local', ['driver' => 'local', 'root' => "{$root}/local"]);
        Storage::disk('rc_local')->put('a/local file.bin', 'from disk');
        expect((new RcloneTransfer)->copy('rc_local', 'rc_dst', ['a/local file.bin' => 9]))->toBe(['a/local file.bin' => false])
            ->and((new RcloneTransfer)->copy('rc_local', 'rc_dst', ['a/local file.bin' => 9]))->toBe(['a/local file.bin' => true])
            ->and(Storage::disk('rc_dst')->get('a/local file.bin'))->toBe('from disk');

        $run = rcloneMigrate();

        expect($run->only(['total', 'migrated', 'mismatched', 'failed']))->toBe(['total' => 6, 'migrated' => 3, 'mismatched' => 3, 'failed' => 0])
            ->and([$one->refresh()->disk, $two->refresh()->disk])->toBe(['rc_dst', 'rc_src'])
            ->and($plain->refresh()->disk)->toBe('rc_dst')
            ->and($unicode->refresh()->disk)->toBe('rc_dst')
            ->and(Storage::disk('rc_dst')->get($plain->getPathRelativeToRoot()))->toBe('payload')
            ->and($conflict->refresh()->disk)->toBe('rc_src')
            ->and(Storage::disk('rc_dst')->get($conflict->getPathRelativeToRoot()))->toBe('else')
            ->and($broken->refresh()->disk)->toBe('rc_src')
            ->and(Storage::disk('rc_dst')->exists($broken->getPathRelativeToRoot()))->toBeFalse();
    } finally {
        $server->stop(0);
        (new Filesystem)->deleteDirectory($root);
    }
});
