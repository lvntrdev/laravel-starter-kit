<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Backup;

/**
 * One backup archive on one disk.
 */
final readonly class BackupArchive
{
    /** A file that was written to this recently may not be complete. */
    private const SETTLE_SECONDS = 60;

    public function __construct(
        public string $disk,
        public string $path,
        public int $size,
        public int $timestamp,
    ) {}

    /** What the panel sends back instead of a disk and a path. */
    public function id(): string
    {
        return hash('sha256', "{$this->disk}|{$this->path}");
    }

    /**
     * Whether the file may still be growing. The panel does not know about a
     * scheduled `backup:run`, so the age of the file counts as well.
     *
     * @param  int|null  $activeSince  BackupRunState::activeSince()
     */
    public function mayBeIncomplete(?int $activeSince): bool
    {
        return $this->timestamp > now()->getTimestamp() - self::SETTLE_SECONDS
            || ($activeSince !== null && $this->timestamp >= $activeSince);
    }

    public function name(): string
    {
        // A name that is not UTF-8 would break the JSON of the whole list.
        return mb_scrub(basename($this->path), 'UTF-8');
    }
}
