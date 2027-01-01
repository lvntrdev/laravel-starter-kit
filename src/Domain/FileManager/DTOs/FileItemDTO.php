<?php

namespace Lvntr\StarterKit\Domain\FileManager\DTOs;

use Illuminate\Support\Facades\Log;
use Lvntr\StarterKit\Domain\FileManager\Support\EmbeddableImage;
use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Shape used by the FileManager frontend for a single file entry.
 *
 * @phpstan-consistent-constructor
 */
readonly class FileItemDTO extends BaseDTO
{
    public function __construct(
        public int $id,
        public ?string $uuid,
        public string $name,
        public string $fileName,
        public string $mimeType,
        public int $size,
        public ?string $folderId,
        public string $url,
        public ?string $createdAt,
        // Appended LAST, with a default, on purpose: this DTO is public API and
        // a consumer may construct it positionally. Slotting a new parameter in
        // front of $createdAt would break every existing call at composer-update
        // time, named arguments included.
        public ?string $publicUrl = null,
        public ?string $embedUrl = null,
    ) {}

    /**
     * @param  FileManagerContextDTO|null  $context  the context the media was
     *                                               listed under. Nullable ONLY for backward compatibility with consumers
     *                                               that call this helper directly; every kit call site threads it in.
     */
    public static function fromModel(Media $media, ?FileManagerContextDTO $context = null): self
    {
        $canSign = false;

        if (self::isTrashed($media)) {
            // Trash is "gone" everywhere else in the kit: the {media} route
            // binder answers 404 for a soft-deleted row on download, preview,
            // rename and share-link creation. getTemporaryUrl() was the one
            // door left open — on a remote disk it signs a GetObject straight
            // against the retained object, so for the life of that signature
            // the bytes are reachable without route binding, without the trash
            // check and without any share revocation. A deleted file gets the
            // in-app route (which 404s while it is trashed) and nothing else.
            $url = self::trashedUrl($media, $context);
        } else {
            try {
                // S3 and friends: a short-lived signed URL is already the safe
                // answer, and it keeps the bytes off the PHP worker.
                $url = $media->getTemporaryUrl(now()->addMinutes(30));
                $canSign = true;
            } catch (RuntimeException) {
                // Local/public disks throw here. The old fallback was
                // Media::getUrl() — a permanent, unauthenticated, non-expiring
                // public link that bypasses FileManagerAuthorizer completely and
                // keeps serving the file after a permission revoke or a move to
                // trash. Hand out the authorized in-app route instead.
                $url = self::previewUrl($media, $context);
            }
        }

        return new self(
            id: (int) $media->id,
            uuid: $media->uuid,
            name: $media->name,
            fileName: $media->file_name,
            mimeType: (string) $media->mime_type,
            size: (int) $media->size,
            folderId: $media->getAttribute('folder_id'),
            url: $url,
            publicUrl: self::publicUrl($media),
            embedUrl: self::embedUrl($media, $canSign),
            createdAt: $media->created_at?->toIso8601String(),
        );
    }

    /**
     * Permanent, unauthenticated URL -- present ONLY for a disk that is already
     * publicly readable, and null everywhere else.
     *
     * $url above is deliberately session-gated, which is right for the file
     * browser but wrong for the one thing that outlives the admin session:
     * an image the editor embeds into rich text as <img src>, persisted and
     * later rendered to visitors who never authenticate. Those need a link
     * that does not depend on the author's session, so the editor stores
     * embedUrl() when there is one, then this field, and $url only when both
     * are null.
     *
     * This adds no exposure: a disk declared 'visibility' => 'public' serves
     * its bytes to anyone with the path regardless of what the API returns.
     * A private disk has no such URL, and null is the honest answer -- you
     * cannot publish from a disk that is not published.
     */
    private static function publicUrl(Media $media): ?string
    {
        if (config("filesystems.disks.{$media->disk}.visibility") !== 'public') {
            return null;
        }

        try {
            return $media->getUrl();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Permanent anonymous address of an embeddable image, or null.
     *
     * Root-relative on purpose (no host, no app base path): it is persisted in
     * rich text and must survive a domain or storage change. An unregistered
     * route is the normal `file-manager.embed.enabled = false` state, so it
     * yields null without a warning.
     *
     * $canSign: whether the disk just produced a temporary URL. The embed route
     * answers 404 for a non-local disk that cannot (FTP, SFTP), so advertising
     * an address there would make the editor store a dead image.
     */
    private static function embedUrl(Media $media, bool $canSign): ?string
    {
        if (! config('file-manager.embed.enabled', true)) {
            return null;
        }

        if (! $canSign && config("filesystems.disks.{$media->disk}.driver") !== 'local') {
            return null;
        }

        // Spatie documents uuid as non-null, but the column is nullable.
        $uuid = $media->getAttribute('uuid');

        if (! is_string($uuid) || $uuid === '' || self::isTrashed($media) || EmbeddableImage::mimeType($media->mime_type) === null || ! EmbeddableImage::inOpenContext($media)) {
            return null;
        }

        try {
            return route('file-manager.embed.show', ['uuid' => $uuid], absolute: false);
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /**
     * Is this row soft-deleted?
     *
     * Asked through the SoftDeletes method rather than the `deleted_at`
     * attribute: the configured media model MAY be Spatie's base class, which
     * has neither the trait nor the column, and a missing-attribute read there
     * would silently answer "not trashed" on some drivers.
     */
    private static function isTrashed(Media $media): bool
    {
        return method_exists($media, 'trashed') && $media->trashed() === true;
    }

    /**
     * The only URL a trashed item may carry: the in-app preview route, which
     * the {media} binder refuses with a 404 for as long as the row stays in
     * the trash, and which starts working again the moment it is restored.
     *
     * Unlike previewUrl() this never falls back to Media::getUrl(). A missing
     * context is not a reason to hand out a permanent storage link for content
     * the user deleted — with no mounted FileManager route there is simply no
     * URL to give, and the empty string is the honest answer.
     */
    private static function trashedUrl(Media $media, ?FileManagerContextDTO $context): string
    {
        try {
            return route('file-manager.files.preview', self::previewRouteParameters($media, $context));
        } catch (RouteNotFoundException) {
            Log::warning('FileManager preview route is not registered; a trashed file is listed without a URL. Mount the FileManager routes to restore trash previews.', [
                'media_id' => $media->getKey(),
            ]);

            return '';
        }
    }

    /**
     * Route parameters for `file-manager.files.preview`.
     *
     * The context travels as a query string because FileManagerRequest reads
     * `context` / `context_id` from there; the media key is the only path
     * segment.
     *
     * @return array<string, mixed>
     */
    private static function previewRouteParameters(Media $media, ?FileManagerContextDTO $context): array
    {
        $parameters = ['media' => $media->getKey()];

        if ($context === null) {
            return $parameters;
        }

        $parameters['context'] = $context->context;

        if ($context->contextId !== null && $context->contextId !== '') {
            $parameters['context_id'] = $context->contextId;
        }

        return $parameters;
    }

    /**
     * URL of the authorized preview route, carrying the context as query
     * parameters — FileManagerRequest::context() reads `context` /
     * `context_id` from the query string, so a plain <img src> authenticates
     * with the session cookie and still passes authorizeRead() plus the
     * media-belongs-to-context guard.
     *
     * Two fallbacks remain, both deployment-time and neither reachable by an
     * attacker (a request cannot make the context null or unregister a route):
     * a direct consumer call that passes no context, and an app that never
     * mounted the FileManager route group. Both keep the previous behaviour
     * rather than emitting a dead URL, and both log a warning naming the file.
     */
    private static function previewUrl(Media $media, ?FileManagerContextDTO $context): string
    {
        if ($context === null) {
            Log::warning('FileItemDTO::fromModel() called without a FileManager context; falling back to the public media URL. Pass the context so the authorized preview route can be used.', [
                'media_id' => $media->getKey(),
            ]);

            return $media->getUrl();
        }

        try {
            return route('file-manager.files.preview', self::previewRouteParameters($media, $context));
        } catch (RouteNotFoundException) {
            Log::warning('FileManager preview route is not registered; falling back to the public media URL. Mount the FileManager routes to stop handing out unauthenticated file links.', [
                'media_id' => $media->getKey(),
            ]);

            return $media->getUrl();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new static(
            id: (int) $data['id'],
            uuid: $data['uuid'] ?? null,
            name: $data['name'],
            fileName: $data['file_name'],
            mimeType: $data['mime_type'],
            size: (int) $data['size'],
            folderId: $data['folder_id'] ?? null,
            url: $data['url'],
            publicUrl: $data['public_url'] ?? null,
            embedUrl: $data['embed_url'] ?? null,
            createdAt: $data['created_at'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'file_name' => $this->fileName,
            'mime_type' => $this->mimeType,
            'size' => $this->size,
            'folder_id' => $this->folderId,
            'url' => $this->url,
            'public_url' => $this->publicUrl,
            'embed_url' => $this->embedUrl,
            'created_at' => $this->createdAt,
        ];
    }
}
