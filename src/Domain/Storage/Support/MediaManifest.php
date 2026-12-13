<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Support;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

/**
 * Every storage object one media row owns, derived from Spatie's own path
 * API and the configured PathGenerator — never from a directory listing:
 * non-`files` collections (avatar, …) share one directory across rows, so a
 * listing would pull in a neighbour's objects.
 *
 * A key missing here is a file the migration would leave behind while the
 * row is switched to the target, so nothing is skipped silently: a generated
 * conversion the owner model no longer registers makes Spatie throw
 * InvalidConversion, and that is left to propagate to the caller.
 */
final class MediaManifest
{
    /**
     * @return list<array{key: string, role: 'original'|'conversion'|'responsive', disk: string}>
     */
    public static function for(Media $media): array
    {
        $disk = (string) $media->disk;
        $conversionsDisk = (string) ($media->conversions_disk ?? $media->disk);

        $entries = [[
            'key' => $media->getPathRelativeToRoot(),
            'role' => 'original',
            'disk' => $disk,
        ]];

        /** @var array<string, mixed> $generated */
        $generated = $media->generated_conversions ?? [];

        foreach ($generated as $name => $isGenerated) {
            // Truthy, like Spatie's hasGeneratedConversion(): over-listing is
            // harmless, skipping a generated file is not.
            if (! $isGenerated) {
                continue;
            }

            $entries[] = [
                'key' => $media->getPathRelativeToRoot((string) $name),
                'role' => 'conversion',
                'disk' => $conversionsDisk,
            ];
        }

        /** @var array<string, mixed> $responsive */
        $responsive = $media->responsive_images ?? [];

        if ($responsive !== []) {
            $directory = PathGeneratorFactory::create($media)->getPathForResponsiveImages($media);

            foreach ($responsive as $group) {
                $fileNames = is_array($group) && is_array($group['urls'] ?? null) ? $group['urls'] : [];

                foreach ($fileNames as $fileName) {
                    $entries[] = [
                        'key' => $directory.(string) $fileName,
                        'role' => 'responsive',
                        'disk' => $conversionsDisk,
                    ];
                }
            }
        }

        return $entries;
    }
}
