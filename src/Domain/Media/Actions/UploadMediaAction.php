<?php

namespace Lvntr\StarterKit\Domain\Media\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\DomainRuleException;
use Spatie\MediaLibrary\HasMedia;

/**
 * Action: Upload a file to a media collection, replacing any existing one.
 */
class UploadMediaAction extends BaseAction
{
    /** @param Model&HasMedia $model */
    public function execute(Model $model, Request $request, string $collection, ?string $inputName = null): void
    {
        $inputName ??= $collection;

        self::assertRealUpload($request->file($inputName));

        // Snapshot the ids BEFORE the write. Clearing first — which this action
        // used to do — destroys the current avatar outright when the incoming
        // file then fails to store (unreadable temp file, full or unreachable
        // disk), leaving the user with no image at all. Adding first means a
        // failed upload simply leaves the existing one in place.
        $previousIds = $model->getMedia($collection)->pluck('id')->all();

        $model->addMediaFromRequest($inputName)
            ->usingFileName(self::diskFileName($request->file($inputName)))
            ->toMediaCollection($collection);

        if ($previousIds === []) {
            return;
        }

        // Queried through the relation rather than getMedia(), whose result the
        // model may still be caching from before the write. A `singleFile()`
        // collection has already trimmed these itself, in which case the query
        // simply returns nothing.
        //
        // Deleted one by one on purpose: Spatie removes the physical file from
        // its MediaObserver, which a mass delete() would bypass.
        $model->media()
            ->where('collection_name', $collection)
            ->whereIn('id', $previousIds)
            ->get()
            ->each(static fn (Model $media) => $media->delete());
    }

    /**
     * Refuse an UploadedFile that did not come from an HTTP upload.
     *
     * A forged one points at any server path, and media-library copies that
     * file to the media disk and deletes the original (GHSA-3f3j-v7xc-j26j).
     * media-library checks this itself since 11.23.15; the kit checks too so
     * an app is covered without a raised dependency floor.
     */
    public static function assertRealUpload(mixed $file): void
    {
        if ($file instanceof UploadedFile && ! $file->isValid()) {
            throw new DomainRuleException(__('validation.uploaded', ['attribute' => 'file']));
        }
    }

    /**
     * Store under a generated name; the client name stays on `media.name`.
     *
     * Every non-FileManager collection shares one directory per model
     * ({model}/{id}/{collection}/). Keeping the client name on disk made a
     * same-named upload overwrite the previous file, and deleting the old
     * row (singleFile, replace-by-upload) then removed the new one with it.
     */
    public static function diskFileName(mixed $file): string
    {
        $extension = $file instanceof UploadedFile ? $file->getClientOriginalExtension() : '';

        return Str::uuid()->toString().($extension !== '' ? '.'.$extension : '');
    }
}
