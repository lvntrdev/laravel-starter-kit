<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup\Actions;

use Illuminate\Support\Facades\Storage;
use Lvntr\StarterKit\Domain\Backup\BackupArchives;
use Lvntr\StarterKit\Domain\Backup\BackupRunState;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Action: Stream one archive through the app.
 *
 * Never a temporary URL: an archive holds the database and the app's keys, and
 * whoever got hold of the address could download it.
 */
class DownloadBackupAction extends BaseAction
{
    public function __construct(
        private readonly BackupArchives $archives,
        private readonly BackupRunState $state,
    ) {}

    /**
     * @throws ApiException 404 no such archive, 409 it may still be written to, 503 the disk does not give the file
     */
    public function execute(string $id): StreamedResponse
    {
        // Read before the listing: a run that ends in between must not let the size
        // of a half written archive through.
        $activeSince = $this->state->activeSince();

        $archive = $this->archives->find($id) ?? throw ApiException::notFound((string) __('sk-backups.errors.not_found'));

        if ($archive->mayBeIncomplete($activeSince)) {
            throw ApiException::conflict((string) __('sk-backups.errors.download_while_written'));
        }

        // Opened here, not in the callback: by then the 200 is already sent.
        try {
            $stream = Storage::disk($archive->disk)->readStream($archive->path);
        } catch (Throwable $e) {
            report($e);
            $stream = null;
        }

        if (! is_resource($stream)) {
            throw new ApiException(503, (string) __('sk-backups.errors.not_readable'));
        }

        activity('audit')->event('downloaded')
            ->withProperties(['disk' => $archive->disk, 'name' => $archive->name()])
            ->log('Backup downloaded');

        return response()->streamDownload(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, $archive->name(), [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $archive->size,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
