<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Actions;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;
use Lvntr\StarterKit\Domain\FileManager\Concerns\ResolvesMediaModel;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Storage\DTOs\MediaMigrationOutcome;
use Lvntr\StarterKit\Domain\Storage\Enums\MediaMigrationStatus;
use Lvntr\StarterKit\Domain\Storage\Support\MediaManifest;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Throwable;

/**
 * Copies every object one media row keeps on `$from` to `$to`, proves each
 * copy by reading it back and comparing SHA-256 + size against the bytes
 * read from the source, and only then switches the row's disk columns.
 *
 * Any problem leaves the row pointing at `$from`, where its files still
 * are; the source is never modified. An object that already exists on the
 * target is never written over: if another media row on the target owns
 * that key (collections outside `files` share one directory per owner) the
 * row is reported even when the bytes match, so two rows never point at
 * one object; an unowned object with identical bytes is accepted as this
 * row's own earlier copy (resume); an unowned object with different bytes,
 * or one that cannot be read, is reported for the operator to move or
 * delete on disk.
 *
 * Keys in `$proven` were already copied and verified by RcloneTransfer;
 * they skip the copy and read-back here, not the ownership check.
 */
final class MigrateMediaAction extends BaseAction
{
    use ResolvesMediaModel;

    private const CHUNK_BYTES = 1048576;

    /**
     * @param  array<string, bool>  $proven  key => the target already held it before rclone ran
     */
    public function execute(Media $media, string $from, string $to, array $proven = []): MediaMigrationOutcome
    {
        $mediaId = (int) $media->getKey();

        // The row state the manifest is derived from; the flip only lands if
        // the stored row still equals it (a conversion regenerated mid-copy
        // bumps updated_at and is not left behind on the source).
        $disk = $media->getRawOriginal('disk');
        $conversionsDisk = $media->getRawOriginal('conversions_disk');
        $updatedAt = $media->getRawOriginal('updated_at');

        // Decided by column, not by manifest entries: a row whose
        // conversions_disk names the source but has no generated conversion
        // still has to stop pointing at it.
        $columns = [];

        if ($disk === $from) {
            $columns['disk'] = $to;
        }

        if ($conversionsDisk === $from) {
            $columns['conversions_disk'] = $to;
        }

        if ($columns === []) {
            return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::Skipped);
        }

        $key = null;

        try {
            $manifest = MediaManifest::for($media);

            foreach ($manifest as $entry) {
                if ($entry['disk'] !== $from) {
                    continue;
                }

                $key = $entry['key'];
                $problem = $this->copy($media, $entry['key'], $entry['role'] === 'original', $from, $to, $proven[$entry['key']] ?? null);

                if ($problem !== null) {
                    return $problem;
                }
            }

            $key = null;

            $affected = $media->getConnection()->transaction(function () use ($media, $manifest, $disk, $conversionsDisk, $updatedAt, $columns): int {
                // updated_at has one-second resolution: a conversion registered
                // within the same second would slip past it. The row is
                // re-read under a lock and its manifest compared to the one
                // that was copied, so a derivative only on the source never
                // gets its row flipped away from it.
                $current = $this->mediaQueryWithTrashed()->whereKey($media->getKey())->lockForUpdate()->first();

                if ($current === null || $this->objects(MediaManifest::for($current)) !== $this->objects($manifest)) {
                    return 0;
                }

                // Query builder on purpose: no model events, no activity log, no
                // timestamp touch, no soft-delete scope (trashed rows migrate too).
                // where() with a null value compiles to IS NULL, i.e. `<=>`.
                return $media->getConnection()
                    ->table($media->getTable())
                    ->where($media->getKeyName(), $media->getKey())
                    ->where('disk', $disk)
                    ->where('conversions_disk', $conversionsDisk)
                    ->where('updated_at', $updatedAt)
                    ->update($columns);
            });
        } catch (Throwable $e) {
            return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::Failed, $key, $e->getMessage());
        }

        if ($affected === 0) {
            return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::ChangedConcurrently);
        }

        return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::Migrated);
    }

    /**
     * Copies one object and proves the target copy. Returns the outcome
     * that keeps the row on the source, or null when the key is verified
     * on the target. I/O errors are thrown and become `failed`.
     */
    private function copy(Media $media, string $key, bool $isOriginal, string $from, string $to, ?bool $proven): ?MediaMigrationOutcome
    {
        $mediaId = (int) $media->getKey();
        $source = Storage::disk($from);
        $target = Storage::disk($to);

        // An object rclone has just created has no other owner.
        if ($proven !== null) {
            return $proven ? $this->ownedByAnother($media, $key, $to) : null;
        }

        $stream = $this->open($source, $key);

        if ($stream === null) {
            if ($source->exists($key) === false) {
                return new MediaMigrationOutcome($mediaId, MediaMigrationStatus::MissingSource, $key);
            }

            throw new RuntimeException("Could not read [{$key}] from disk [{$from}].");
        }

        $temp = null;
        $existing = null;
        $readBack = null;

        try {
            $temp = tmpfile();

            if ($temp === false) {
                throw new RuntimeException('Could not create a temporary file.');
            }

            [$hash, $bytes] = $this->digest($stream, $temp);

            if ($isOriginal && $bytes !== (int) $media->size) {
                return new MediaMigrationOutcome(
                    $mediaId,
                    MediaMigrationStatus::Mismatch,
                    $key,
                    "Source holds {$bytes} bytes, media.size is {$media->size}.",
                );
            }

            $existing = $this->open($target, $key);

            if ($existing !== null) {
                // Ownership first: a key another row already points at is
                // never shared, identical bytes or not — flipping this row
                // onto it would let deleting either row destroy the other's
                // file.
                if (($owned = $this->ownedByAnother($media, $key, $to)) !== null) {
                    return $owned;
                }

                // Unowned with identical bytes: this row's own earlier copy
                // (a previous run). This read is the verification, nothing
                // is written.
                if ($this->digest($existing) === [$hash, $bytes]) {
                    return null;
                }

                // Unowned with different bytes: whose file it is cannot be
                // told from the database, so it is never written over.
                return new MediaMigrationOutcome(
                    $mediaId,
                    MediaMigrationStatus::Mismatch,
                    $key,
                    "Target key holds a different file that no media row owns; move or delete it on disk [{$to}] and run again.",
                );
            }

            // An object that is there but cannot be read (a transient error,
            // a per-object permission) could be a neighbour's file whose
            // ownership is unknowable from its bytes: never written over.
            if ($target->exists($key) !== false) {
                throw new RuntimeException("[{$key}] exists on disk [{$to}] but could not be read; it is not overwritten.");
            }

            rewind($temp);

            if ($target->writeStream($key, $temp) === false) {
                throw new RuntimeException("Could not write [{$key}] to disk [{$to}].");
            }

            $readBack = $this->open($target, $key);

            if ($readBack === null) {
                throw new RuntimeException("Could not read [{$key}] back from disk [{$to}].");
            }

            [$targetHash, $targetBytes] = $this->digest($readBack);

            if ($targetHash !== $hash || $targetBytes !== $bytes) {
                return new MediaMigrationOutcome(
                    $mediaId,
                    MediaMigrationStatus::Mismatch,
                    $key,
                    "Target copy differs from the source (target {$targetBytes} bytes, source {$bytes} bytes, SHA-256 ".($targetHash === $hash ? 'equal' : 'different').').',
                );
            }

            return null;
        } finally {
            // Remote adapters may already have closed the handle they got.
            foreach ([$stream, $temp, $existing, $readBack] as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }
    }

    private function ownedByAnother(Media $media, string $key, string $to): ?MediaMigrationOutcome
    {
        $owner = $this->ownerOnTarget($media, $key, $to);

        return $owner === null ? null : new MediaMigrationOutcome(
            (int) $media->getKey(),
            MediaMigrationStatus::Mismatch,
            $key,
            "Target key is already used by media row #{$owner}; rename one of them and run again.",
        );
    }

    /**
     * Id of another media row (trashed included) on `$to` whose manifest
     * has `$key` there. Candidates are the owner id's rows whose generated
     * directories (original, conversions, responsive images) contain the
     * key, asked of the configured PathGenerator itself: MediaPathGenerator
     * lowercases the model basename and turns collection dots into slashes,
     * so different model types or collection names (`documents.contracts`
     * and `documents/contracts`, or `documents.conversions` and the
     * conversions of `documents`) can share a directory. Asked for every
     * key that already exists on the target, before its bytes are compared.
     * A candidate manifest that cannot be built throws, so ownership is
     * never decided on a guess.
     */
    private function ownerOnTarget(Media $media, string $key, string $to): ?int
    {
        // A FileManager `files` row lives under a directory named by its own
        // uuid (or id, before uuids), so it can only own a key that contains
        // that segment. Only such `files` rows are candidates: a large file
        // bucket (GlobalFileBucket) never turns a rollback quadratic.
        $segments = explode('/', $key);

        $neighbours = $this->mediaQueryWithTrashed()
            ->where('model_id', $media->model_id)
            ->whereKeyNot($media->getKey())
            ->where(fn (Builder $query) => $query
                ->where('collection_name', '!=', 'files')
                ->orWhere(fn (Builder $files) => $files
                    ->where('collection_name', 'files')
                    ->where(fn (Builder $id) => $id
                        ->whereIn('uuid', array_values(array_filter($segments, Str::isUuid(...))))
                        ->orWhereIn($media->getKeyName(), array_values(array_filter($segments, 'ctype_digit'))))))
            ->where(fn (Builder $query) => $query->where('disk', $to)->orWhere('conversions_disk', $to))
            ->get();

        foreach ($neighbours as $neighbour) {
            $generator = PathGeneratorFactory::create($neighbour);
            $directories = [
                $generator->getPath($neighbour),
                $generator->getPathForConversions($neighbour),
                $generator->getPathForResponsiveImages($neighbour),
            ];

            if (! array_any($directories, static fn (string $directory): bool => str_starts_with($key, $directory))) {
                continue;
            }

            foreach (MediaManifest::for($neighbour) as $entry) {
                if ($entry['disk'] === $to && $entry['key'] === $key) {
                    return (int) $neighbour->getKey();
                }
            }
        }

        return null;
    }

    /**
     * Order-independent identity of a manifest: its `disk:key` pairs.
     *
     * @param  list<array{key: string, role: string, disk: string}>  $manifest
     * @return list<string>
     */
    private function objects(array $manifest): array
    {
        $objects = array_map(static fn (array $entry): string => $entry['disk'].':'.$entry['key'], $manifest);
        sort($objects);

        return $objects;
    }

    /**
     * A disk with `throw => false` reports an unreadable key as null, one
     * with `throw => true` as UnableToReadFile; both mean "no stream".
     *
     * @return resource|null
     */
    private function open(Filesystem $disk, string $key)
    {
        try {
            $stream = $disk->readStream($key);
        } catch (UnableToReadFile) {
            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    /**
     * SHA-256 and byte count of everything read from `$stream`, hashed from
     * the bytes as they are read. With `$sink`, every chunk is also written
     * there in full; a short write (disk full) throws rather than letting a
     * truncated temp copy be uploaded and "verified" against itself.
     *
     * @param  resource  $stream
     * @param  resource|null  $sink
     * @return array{0: string, 1: int}
     */
    private function digest($stream, $sink = null): array
    {
        $context = hash_init('sha256');
        $bytes = 0;

        while (! feof($stream)) {
            $chunk = fread($stream, self::CHUNK_BYTES);

            if ($chunk === false) {
                throw new RuntimeException('Reading the object stream failed.');
            }

            if ($chunk === '') {
                if (feof($stream)) {
                    break;
                }

                // A blocking stream only returns nothing at EOF; anything
                // else is a stalled or timed-out connection.
                throw new RuntimeException('The object stream stalled before EOF.');
            }

            hash_update($context, $chunk);
            $bytes += strlen($chunk);

            if ($sink !== null && fwrite($sink, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('Could not write the temporary copy (disk full?).');
            }
        }

        return [hash_final($context), $bytes];
    }
}
