<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FileManager\Support;

use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Which media the anonymous embed route may serve: MIME type and context.
 *
 * Single source of truth for EmbedController (what is served) and
 * FileItemDTO::embedUrl() (what gets an address), so a listing can never
 * advertise an image the route refuses.
 *
 * An allowlist, not "image/* minus SVG": the bytes are rendered inline on the
 * application origin, and a type nobody thought of must fail closed.
 */
final class EmbeddableImage
{
    /**
     * @var array<int, string>
     */
    private const MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/bmp',
    ];

    /**
     * The normalised MIME type when it is embeddable, null otherwise.
     *
     * Callers that send a Content-Type must send this value, never the raw
     * stored string.
     */
    public static function mimeType(?string $storedMimeType): ?string
    {
        $mimeType = strtolower(trim(explode(';', (string) $storedMimeType, 2)[0]));

        return in_array($mimeType, self::MIME_TYPES, true) ? $mimeType : null;
    }

    /**
     * Does the media belong to a context opened in `file-manager.embed.contexts`?
     *
     * The default is repeated here because the package config is merged one
     * level deep: a published `embed` block without `contexts` must stay
     * limited to the shared library, never open everything.
     */
    public static function inOpenContext(Media $media): bool
    {
        $context = app(ContextRegistry::class)->keyForModel((string) $media->model_type);

        return $context !== null
            && in_array($context, (array) config('file-manager.embed.contexts', ['global']), true);
    }
}
