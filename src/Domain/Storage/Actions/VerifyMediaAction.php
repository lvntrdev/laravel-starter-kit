<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Actions;

use Illuminate\Support\Facades\Storage;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Storage\DTOs\MediaMigrationOutcome;
use Lvntr\StarterKit\Domain\Storage\Enums\MediaMigrationStatus;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Proves that every object one media row keeps on `$disk` is there: each
 * manifest key must exist, and the original's size must equal `media.size`.
 * Metadata only (no download); the copy itself was hash-verified when it
 * was migrated. Read-only: nothing is written or switched.
 */
final class VerifyMediaAction extends BaseAction
{
    public function execute(Media $media, string $disk): MediaMigrationOutcome
    {
        $mediaId = (int) $media->getKey();

        // Same column rule as MigrateMediaAction: a row that does not point
        // at `$disk` has nothing to prove there.
        if ($media->getRawOriginal('disk') !== $disk && $media->getRawOriginal('conversions_disk') !== $disk) {
            return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::Skipped);
        }

        $key = null;

        try {
            $filesystem = Storage::disk($disk);

            foreach (MediaManifest::for($media) as $entry) {
                if ($entry['disk'] !== $disk) {
                    continue;
                }

                $key = $entry['key'];

                // fileExists(), not exists(): a directory at a derivative's
                // key must not stand in for the missing object.
                if (! $filesystem->fileExists($key)) {
                    return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::MissingSource, $key);
                }

                if ($entry['role'] === 'original' && ($size = $filesystem->size($key)) !== (int) $media->size) {
                    return new MediaMigrationOutcome(
                        $mediaId,
                        MediaMigrationStatus::Mismatch,
                        $key,
                        "Disk holds {$size} bytes, media.size is {$media->size}.",
                    );
                }
            }
        } catch (Throwable $e) {
            return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::Failed, $key, $e->getMessage());
        }

        return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::Verified);
    }
}
