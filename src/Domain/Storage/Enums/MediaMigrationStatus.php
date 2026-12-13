<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Enums;

/**
 * Per-media-row outcome of a migrate or verify pass.
 * Labels live in `sk-storage.status.<value>`.
 */
enum MediaMigrationStatus: string
{
    case Migrated = 'migrated';
    case Skipped = 'skipped';
    case MissingSource = 'missing_source';
    case Mismatch = 'mismatch';
    case ChangedConcurrently = 'changed_concurrently';
    case Failed = 'failed';
    case Verified = 'verified';
}
