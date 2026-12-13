<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Exceptions;

use Lvntr\StarterKit\Exceptions\DomainRuleException;
use Throwable;

/**
 * Refusal raised by the storage migration engine.
 *
 * `$reason` is the machine-readable code (HTTP `errors.reason`, CLI exit
 * reporting); the message is its translation `sk-storage.reason.<reason>`.
 * Extends {@see DomainRuleException} so an uncaught refusal still maps to
 * HTTP 422 through the central exception handler.
 */
class StorageMigrationException extends DomainRuleException
{
    public const SAME_DISK = 'same_disk';

    public const UNKNOWN_DISK = 'unknown_disk';

    public const VISIBILITY_MISMATCH = 'visibility_mismatch';

    public const TARGET_PROBE_FAILED = 'target_probe_failed';

    public const SOURCE_UNREADABLE = 'source_unreadable';

    public const ALREADY_RUNNING = 'already_running';

    public const PURGE_PRECONDITION = 'purge_precondition';

    private function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct(__('sk-storage.reason.'.$reason), 0, $previous);
    }

    public static function sameDisk(): self
    {
        return new self(self::SAME_DISK);
    }

    public static function unknownDisk(): self
    {
        return new self(self::UNKNOWN_DISK);
    }

    public static function visibilityMismatch(): self
    {
        return new self(self::VISIBILITY_MISMATCH);
    }

    public static function targetProbeFailed(?Throwable $previous = null): self
    {
        return new self(self::TARGET_PROBE_FAILED, $previous);
    }

    public static function sourceUnreadable(?Throwable $previous = null): self
    {
        return new self(self::SOURCE_UNREADABLE, $previous);
    }

    public static function alreadyRunning(): self
    {
        return new self(self::ALREADY_RUNNING);
    }

    public static function purgePrecondition(): self
    {
        return new self(self::PURGE_PRECONDITION);
    }
}
