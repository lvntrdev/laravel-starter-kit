<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Lvntr\StarterKit\Domain\Backup\BackupArchive;
use Lvntr\StarterKit\Domain\Backup\BackupArchives;
use Lvntr\StarterKit\Domain\Backup\BackupRunState;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;
use Throwable;

/**
 * Action: Delete one archive from its disk. It cannot be brought back.
 */
class DeleteBackupAction extends BaseAction
{
    public function __construct(
        private readonly BackupArchives $archives,
        private readonly BackupRunState $state,
    ) {}

    /**
     * @throws ApiException 404 no such archive, 409 a backup is active, 503 the disk refused
     */
    public function execute(string $id): void
    {
        // The archive being written may already be in the listing.
        if ($this->state->isActive()) {
            throw ApiException::conflict((string) __('sk-backups.errors.delete_while_active'));
        }

        $archive = $this->archives->find($id) ?? throw ApiException::notFound((string) __('sk-backups.errors.not_found'));

        // Audit first: a rollback takes the row back, nothing brings the file back.
        DB::transaction(function () use ($archive): void {
            activity('audit')->event('deleted')
                ->withProperties(['disk' => $archive->disk, 'name' => $archive->name()])
                ->log('Backup deleted');

            if (! $this->delete($archive)) {
                throw new ApiException(503, (string) __('sk-backups.errors.not_deleted'));
            }
        });
    }

    /** A disk answers false or throws, depending on its `throw` option. */
    private function delete(BackupArchive $archive): bool
    {
        try {
            return Storage::disk($archive->disk)->delete($archive->path);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
