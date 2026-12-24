<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup\Queries;

use Lvntr\StarterKit\Domain\Backup\Actions\StartBackupAction;
use Lvntr\StarterKit\Domain\Backup\BackupArchive;
use Lvntr\StarterKit\Domain\Backup\BackupArchives;
use Lvntr\StarterKit\Domain\Backup\BackupRunState;

/**
 * Query: Everything the Settings > Backups screen shows.
 */
class BackupIndexQuery
{
    public function __construct(
        private readonly BackupArchives $archives,
        private readonly BackupRunState $state,
        private readonly StartBackupAction $start,
    ) {}

    /**
     * @return array{
     *     installed: bool,
     *     can_start: bool,
     *     start_blocked_reason: string|null,
     *     run: array{status: string, requested_at: string, finished_at: string|null, error: string|null}|null,
     *     archives: list<array{id: string, disk: string, name: string, size: int, created_at: string, is_newest: bool, can_download: bool}>,
     *     disk_errors: list<array{disk: string, message: string}>
     * }
     */
    public function get(): array
    {
        // Read once, before the listing: a run that ends in between must not show
        // as finished while its archive is missing or the start is still blocked.
        $run = $this->state->forPanel();
        $activeSince = $this->state->activeSince();
        $active = in_array($run['status'] ?? null, BackupRunState::ACTIVE, true);
        $blocked = $this->start->refusal() ?? ($active ? (string) __('sk-backups.blocked.active') : null);
        ['archives' => $archives, 'errors' => $errors] = $this->archives->newest();

        return [
            'installed' => $this->archives->installed(),
            'can_start' => $blocked === null,
            'start_blocked_reason' => $blocked,
            'run' => $run,
            'archives' => array_map(static fn (BackupArchive $archive, int $index): array => [
                'id' => $archive->id(),
                'disk' => $archive->disk,
                'name' => $archive->name(),
                'size' => $archive->size,
                'created_at' => now()->setTimestamp($archive->timestamp)->toIso8601String(),
                'is_newest' => $index === 0,
                'can_download' => ! $archive->mayBeIncomplete($activeSince),
            ], $archives, array_keys($archives)),
            'disk_errors' => $errors,
        ];
    }
}
