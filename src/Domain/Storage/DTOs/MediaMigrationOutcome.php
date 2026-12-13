<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;
use Lvntr\StarterKit\Domain\Storage\Enums\MediaMigrationStatus;

/**
 * Result of migrating or verifying one media row. `$key` names the object
 * that decided the outcome (null when the row as a whole succeeded).
 */
final readonly class MediaMigrationOutcome extends BaseDTO
{
    public function __construct(
        public int $mediaId,
        public MediaMigrationStatus $status,
        public ?string $key = null,
        public ?string $message = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $status = $data['status'];

        return new self(
            mediaId: (int) $data['media_id'],
            status: $status instanceof MediaMigrationStatus ? $status : MediaMigrationStatus::from((string) $status),
            key: isset($data['key']) ? (string) $data['key'] : null,
            message: isset($data['message']) ? (string) $data['message'] : null,
        );
    }
}
