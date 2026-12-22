<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Controllers\FileManager;

use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Lvntr\StarterKit\Domain\FileManager\Concerns\ResolvesMediaModel;
use Lvntr\StarterKit\Domain\FileManager\Support\EmbeddableImage;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * FileManager — permanent anonymous image address.
 *
 *   GET file-manager/embed/{uuid} — serves a raster image of the `files`
 *                                   collection, from the contexts opened in
 *                                   `file-manager.embed.contexts` (public,
 *                                   no signature)
 *
 * Rich text persists this address in <img src> and shows it to visitors who
 * never authenticate. The uuid is unguessable but not a secret (it is part of
 * every storage path), so the context allowlist is what keeps private files
 * private. Every refusal is the same 404: the response must not reveal whether a uuid exists,
 * is trashed, or belongs to something this route does not serve.
 */
class EmbedController extends Controller
{
    use ResolvesMediaModel;

    /**
     * Kept shorter than the signed URL below, so a cached redirect never
     * points at an expired signature.
     */
    private const CACHE_CONTROL = 'public, max-age=300';

    private const TEMPORARY_URL_MINUTES = 10;

    /**
     * Takes the raw uuid, not a bound model: the route drops the `web` group
     * and SubstituteBindings with it.
     *
     * @OA\Get(
     *   path="/file-manager/embed/{uuid}",
     *   summary="Serve an embedded image",
     *   description="Permanent anonymous address of a raster image in the files collection.",
     *   tags={"FileManager"},
     *
     *   @OA\Parameter(name="uuid", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\Response(response=200, description="Image (local disk)"),
     *   @OA\Response(response=302, description="Redirect to a temporary storage URL (remote disk)"),
     *   @OA\Response(response=404, description="Image not found or not embeddable")
     * )
     */
    public function show(string $uuid): BinaryFileResponse|RedirectResponse
    {
        // The route file already skips registration when this is off. Checked
        // again because a stale route cache would keep the route alive.
        if (! config('file-manager.embed.enabled', true)) {
            abort(404);
        }

        // The configured model's SoftDeletes scope keeps trashed rows out.
        /** @var Media|null $media */
        $media = $this->mediaModel()::query()
            ->where('uuid', $uuid)
            ->where('collection_name', 'files')
            ->first();

        $mimeType = EmbeddableImage::mimeType($media?->mime_type);

        if ($media === null || $mimeType === null || ! EmbeddableImage::inOpenContext($media)) {
            abort(404);
        }

        if (config("filesystems.disks.{$media->disk}.driver") === 'local') {
            return $this->serveLocal($media, $mimeType);
        }

        return $this->redirectToStorage($media);
    }

    private function serveLocal(Media $media, string $mimeType): BinaryFileResponse
    {
        $path = Storage::disk($media->disk)->path($media->getPathRelativeToRoot());

        if (! is_file($path) || ! is_readable($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => self::CACHE_CONTROL,
        ]);
    }

    private function redirectToStorage(Media $media): RedirectResponse
    {
        try {
            $url = $media->getTemporaryUrl(now()->addMinutes(self::TEMPORARY_URL_MINUTES));
        } catch (RuntimeException|InvalidArgumentException) {
            // The disk cannot sign URLs, or is gone or misconfigured (that is
            // the InvalidArgumentException). A permanent storage URL is not a
            // substitute: it would outlive a trash or delete.
            abort(404);
        }

        return redirect()->away($url)->withHeaders(['Cache-Control' => self::CACHE_CONTROL]);
    }
}
