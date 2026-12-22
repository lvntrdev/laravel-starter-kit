<?php

/*
|--------------------------------------------------------------------------
| FileManager — Embed Route (permanent anonymous image address)
|--------------------------------------------------------------------------
|
| `file-manager.embed.show` is what rich text stores in <img src>. It carries
| no signature and no session, so these tests pin the two things that keep it
| safe: WHAT it serves (raster images of the `files` collection only, one
| indistinguishable 404 for everything else) and HOW (never a cookie on a
| `Cache-Control: public` response, even mounted inside the panel group).
|
| Harness traps:
|   (a) Storage::fake() always installs a temporary-URL callback and leaves the
|       disk's configured `driver` alone. The remote cases set a non-local
|       driver themselves; the "cannot sign" case uses Storage::set() with a
|       plain disk instead of a fake.
|   (b) The route is registered at provider boot. Changing the config inside a
|       test does not unregister it — fmEmbedRemount() reloads the route file
|       into an empty collection.
|
*/

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lvntr\StarterKit\Domain\FileManager\DTOs\FileItemDTO;
use Lvntr\StarterKit\Domain\FileManager\Support\ContextRegistry;
use Lvntr\StarterKit\Facades\FileManager;
use Lvntr\StarterKit\Tests\Stubs\TestMedia;
use Lvntr\StarterKit\Tests\Stubs\TestOwner;

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

/**
 * @param  array<string, mixed>  $overrides
 */
function fmEmbedInsertMedia(array $overrides = []): TestMedia
{
    $id = DB::table('media')->insertGetId([
        // Owned by the shared library, the only context open by default.
        'model_type' => config('file-manager.models.global_bucket'),
        'model_id' => (string) Str::uuid(),
        'uuid' => (string) Str::uuid(),
        'collection_name' => 'files',
        'name' => 'photo',
        'file_name' => 'photo.png',
        'mime_type' => 'image/png',
        'disk' => 'public',
        'conversions_disk' => null,
        'size' => 1024,
        'manipulations' => '[]',
        'custom_properties' => '[]',
        'generated_conversions' => '[]',
        'responsive_images' => '[]',
        'order_column' => null,
        'folder_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
        'deleted_at' => null,
        ...$overrides,
    ]);

    return TestMedia::withTrashed()->findOrFail($id);
}

/**
 * A row whose bytes really exist on the disk, so a 404 can only come from the
 * guard under test and never from a missing file.
 *
 * @param  array<string, mixed>  $overrides
 */
function fmEmbedStoredMedia(array $overrides = []): TestMedia
{
    Storage::fake('public');

    $media = fmEmbedInsertMedia($overrides);
    Storage::disk('public')->put($media->getPathRelativeToRoot(), 'embed-bytes');

    return $media;
}

function fmEmbedPath(TestMedia $media): string
{
    return '/file-manager/embed/'.$media->uuid;
}

/**
 * Reload the vendor route file into an EMPTY collection, the way a consumer
 * mounts it, with the feature flag already in its final state.
 *
 * @param  array<int, string>  $middleware
 */
function fmEmbedRemount(bool $enabled, array $middleware = ['web', 'auth']): void
{
    config(['file-manager.embed.enabled' => $enabled]);

    Route::setRoutes(new RouteCollection);
    Route::middleware($middleware)->group(fn () => FileManager::routes());
    Route::getRoutes()->refreshNameLookups();
}

/**
 * Register a disk whose configured driver is not `local`.
 */
function fmEmbedRemoteDisk(string $disk, string $driver): string
{
    config(["filesystems.disks.{$disk}" => ['driver' => $driver]]);

    return $disk;
}

function fmEmbedAssertPubliclyCacheable(TestResponse $response): void
{
    // Symfony reorders the directives; assert each one, not the string.
    expect($response->baseResponse->headers->hasCacheControlDirective('public'))->toBeTrue()
        ->and($response->baseResponse->headers->hasCacheControlDirective('private'))->toBeFalse()
        ->and((int) $response->baseResponse->headers->getCacheControlDirective('max-age'))->toBe(300)
        ->and($response->headers->getCookies())->toBe([]);
}

// ──────────────────────────────────────────────────────────────────────────────
// A) Anonymous serving from a local disk
// ──────────────────────────────────────────────────────────────────────────────

it('serves a png to an anonymous visitor, cacheable and without cookies', function (): void {
    $media = fmEmbedStoredMedia();

    $response = $this->get(fmEmbedPath($media));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        // No disposition header at all: browsers render the image inline.
        ->and($response->headers->get('Content-Disposition'))->toBeNull()
        ->and($response->streamedContent())->toBe('embed-bytes');
    fmEmbedAssertPubliclyCacheable($response);
});

it('sends the normalised MIME type, never the raw stored string', function (): void {
    $media = fmEmbedStoredMedia(['mime_type' => ' IMAGE/PNG ; charset=binary']);

    $response = $this->get(fmEmbedPath($media));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/png');
});

it('serves every allowlisted raster type', function (string $mimeType): void {
    $media = fmEmbedStoredMedia(['mime_type' => $mimeType]);

    $response = $this->get(fmEmbedPath($media));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe($mimeType);
})->with(['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif', 'image/bmp']);

// ──────────────────────────────────────────────────────────────────────────────
// B) Mounted inside the authenticated panel group
// ──────────────────────────────────────────────────────────────────────────────

it('stays anonymous and cookie-free when mounted under web + auth', function (): void {
    $media = fmEmbedStoredMedia();
    fmEmbedRemount(enabled: true, middleware: ['web', 'auth']);

    // Premise: the outer group really is on the route, so the exclusion is
    // what removes it.
    expect(Route::getRoutes()->getByName('file-manager.embed.show')->middleware())
        ->toContain('web', 'auth');

    // Control 1: a sibling in the same group refuses an anonymous visitor.
    $this->getJson('/file-manager/tree')->assertUnauthorized();

    // Control 2: share.show drops `auth` but keeps `web`, and does set the
    // session and XSRF cookies. Without this, "no cookie" proves nothing.
    $share = $this->get(URL::temporarySignedRoute('file-manager.share.show', now()->addHour(), ['media' => $media->getKey()]));
    $share->assertOk();
    $share->assertCookie((string) config('session.cookie'));
    $share->assertCookie('XSRF-TOKEN');

    $response = $this->get(fmEmbedPath($media));

    $response->assertOk();
    $response->assertCookieMissing((string) config('session.cookie'));
    $response->assertCookieMissing('XSRF-TOKEN');
    fmEmbedAssertPubliclyCacheable($response);
});

it('stays anonymous under an explicit web guard', function (): void {
    $media = fmEmbedStoredMedia();
    fmEmbedRemount(enabled: true, middleware: ['web', 'auth:web']);

    $this->getJson('/file-manager/tree')->assertUnauthorized();
    $this->get(fmEmbedPath($media))->assertOk();
});

it('counts requests in its own throttle bucket', function (): void {
    $media = fmEmbedStoredMedia();

    $this->get(fmEmbedPath($media))->assertHeader('X-RateLimit-Limit', 240);
    $this->get(fmEmbedPath($media))->assertHeader('X-RateLimit-Remaining', 238);

    // share.show uses the unprefixed key (domain + IP) that upload, register
    // and 2FA share. Two image loads must not have touched it.
    $this->get(URL::temporarySignedRoute('file-manager.share.show', now()->addHour(), ['media' => $media->getKey()]))
        ->assertOk()
        ->assertHeader('X-RateLimit-Remaining', 59);
});

// ──────────────────────────────────────────────────────────────────────────────
// C) One 404 for every refusal
// ──────────────────────────────────────────────────────────────────────────────

it('returns 404 for an unknown uuid', function (): void {
    $this->get('/file-manager/embed/'.Str::uuid())->assertNotFound();
});

it('returns 404 while the media is trashed and serves it again after restore', function (): void {
    $media = fmEmbedStoredMedia();
    $this->get(fmEmbedPath($media))->assertOk();

    $media->delete();
    expect(Storage::disk('public')->exists($media->getPathRelativeToRoot()))->toBeTrue();
    $this->get(fmEmbedPath($media))->assertNotFound();

    $media->restore();
    $this->get(fmEmbedPath($media))->assertOk();
});

it('serves a private context only after it is opened in embed.contexts', function (): void {
    // Installed apps bind the registry as a singleton in AppServiceProvider.
    app()->singleton(ContextRegistry::class);
    app(ContextRegistry::class)->register('fm-embed-owner', [
        'model' => TestOwner::class,
        'path' => 'fm-embed-owner/{id}/files',
        'resolve' => fn (?string $id) => TestOwner::query()->findOrFail($id),
        'authorize' => fn (): bool => true,
    ]);
    $media = fmEmbedStoredMedia(['model_type' => TestOwner::class]);

    // Closed by default, and also when a published `embed` block has no `contexts`.
    $this->get(fmEmbedPath($media))->assertNotFound();
    expect(FileItemDTO::fromModel($media)->embedUrl)->toBeNull();
    config(['file-manager.embed' => ['enabled' => true]]);
    $this->get(fmEmbedPath($media))->assertNotFound();

    config(['file-manager.embed.contexts' => ['global', 'fm-embed-owner']]);
    $this->get(fmEmbedPath($media))->assertOk();
    expect(FileItemDTO::fromModel($media)->embedUrl)->toBe(fmEmbedPath($media));
});

it('returns 404 for media whose owner matches no context', function (): void {
    $this->get(fmEmbedPath(fmEmbedStoredMedia(['model_type' => 'fm-unknown-owner'])))->assertNotFound();
});

it('returns 404 for media outside the files collection', function (): void {
    $this->get(fmEmbedPath(fmEmbedStoredMedia(['collection_name' => 'avatars'])))->assertNotFound();
});

it('returns 404 for anything that is not an allowlisted raster image', function (?string $mimeType): void {
    $this->get(fmEmbedPath(fmEmbedStoredMedia(['mime_type' => $mimeType])))->assertNotFound();
})->with([
    'pdf' => 'application/pdf',
    'svg+xml' => 'image/svg+xml',
    'svg' => 'image/svg',
    'uppercase parameterised svg' => 'IMAGE/SVG+XML; charset=utf-8',
    'html with an image parameter' => 'text/html; image/png',
    'unlisted image type' => 'image/tiff',
    'empty' => '',
    'null' => null,
]);

it('returns 404, not 500, when the local file is missing', function (): void {
    Storage::fake('public');

    $this->get(fmEmbedPath(fmEmbedInsertMedia()))->assertNotFound();
});

// ──────────────────────────────────────────────────────────────────────────────
// D) Remote disks
// ──────────────────────────────────────────────────────────────────────────────

it('redirects to a ten-minute temporary URL on a remote disk', function (): void {
    $this->freezeSecond();

    $disk = fmEmbedRemoteDisk('fm_embed_s3', 's3');
    Storage::fake($disk);
    Storage::disk($disk)->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration): string => 'https://cdn.test/'.$path.'?expires='.$expiration->getTimestamp(),
    );
    $media = fmEmbedInsertMedia(['disk' => $disk]);

    $response = $this->get(fmEmbedPath($media));

    $response->assertRedirect('https://cdn.test/'.$media->getPathRelativeToRoot().'?expires='.now()->addMinutes(10)->getTimestamp());
    fmEmbedAssertPubliclyCacheable($response);
});

it('returns 404, not 500, on a remote disk that cannot sign temporary URLs', function (): void {
    $disk = fmEmbedRemoteDisk('fm_embed_ftp', 'ftp');
    Storage::set($disk, Storage::build(['driver' => 'local', 'root' => sys_get_temp_dir().'/'.$disk]));
    $media = fmEmbedInsertMedia(['disk' => $disk]);

    // Premise: this disk really throws, unlike a Storage::fake() one.
    expect(fn () => $media->getTemporaryUrl(now()->addMinute()))->toThrow(RuntimeException::class);

    $this->get(fmEmbedPath($media))->assertNotFound();
});

it('returns 404, not 500, when the disk no longer exists', function (): void {
    $this->get(fmEmbedPath(fmEmbedInsertMedia(['disk' => 'fm_embed_removed'])))->assertNotFound();
});

// ──────────────────────────────────────────────────────────────────────────────
// E) embed.enabled = false
// ──────────────────────────────────────────────────────────────────────────────

it('does not register the route when embed.enabled is false', function (): void {
    $media = fmEmbedStoredMedia();

    fmEmbedRemount(enabled: true);
    expect(Route::has('file-manager.embed.show'))->toBeTrue();

    fmEmbedRemount(enabled: false);
    expect(Route::has('file-manager.embed.show'))->toBeFalse()
        // The rest of the file still loaded — the flag removes one route only.
        ->and(Route::has('file-manager.share.show'))->toBeTrue();
    $this->get(fmEmbedPath($media))->assertNotFound();
});

it('honours the flag while the route is still registered, as with a stale route cache', function (): void {
    $media = fmEmbedStoredMedia();
    $this->get(fmEmbedPath($media))->assertOk();

    config(['file-manager.embed.enabled' => false]);

    expect(Route::has('file-manager.embed.show'))->toBeTrue()
        ->and(FileItemDTO::fromModel($media)->embedUrl)->toBeNull();
    $this->get(fmEmbedPath($media))->assertNotFound();
});

// ──────────────────────────────────────────────────────────────────────────────
// F) FileItemDTO::embedUrl — the address the listing hands to the editor
// ──────────────────────────────────────────────────────────────────────────────

it('gives a png a root-relative embed_url that the route serves', function (): void {
    $media = fmEmbedStoredMedia();

    $payload = FileItemDTO::fromModel($media)->toArray();

    expect($payload['embed_url'])->toBe('/file-manager/embed/'.$media->uuid);
    $this->get($payload['embed_url'])->assertOk();
});

it('leaves embed_url null for a type the route refuses', function (string $mimeType): void {
    $media = fmEmbedStoredMedia(['mime_type' => $mimeType]);

    expect(FileItemDTO::fromModel($media)->embedUrl)->toBeNull();
})->with(['application/pdf', 'image/svg+xml', 'IMAGE/SVG+XML; charset=utf-8', 'image/tiff']);

it('gives a remote image an embed_url only when the disk can sign', function (): void {
    $s3 = fmEmbedRemoteDisk('fm_embed_s3', 's3');
    Storage::fake($s3);
    $signable = fmEmbedInsertMedia(['disk' => $s3]);

    $ftp = fmEmbedRemoteDisk('fm_embed_ftp', 'ftp');
    Storage::set($ftp, Storage::build(['driver' => 'local', 'root' => sys_get_temp_dir().'/'.$ftp]));
    $unsignable = fmEmbedInsertMedia(['disk' => $ftp]);

    expect(FileItemDTO::fromModel($signable)->embedUrl)->toBe(fmEmbedPath($signable))
        ->and(FileItemDTO::fromModel($unsignable)->embedUrl)->toBeNull();
});

it('leaves embed_url null for a trashed row', function (): void {
    $media = fmEmbedStoredMedia();
    $media->delete();

    expect(FileItemDTO::fromModel($media)->embedUrl)->toBeNull();
});

it('leaves embed_url null when embed.enabled is false', function (): void {
    $media = fmEmbedStoredMedia();

    fmEmbedRemount(enabled: true);
    expect(FileItemDTO::fromModel($media)->embedUrl)->not->toBeNull();

    fmEmbedRemount(enabled: false);
    expect(FileItemDTO::fromModel($media)->embedUrl)->toBeNull();
});
