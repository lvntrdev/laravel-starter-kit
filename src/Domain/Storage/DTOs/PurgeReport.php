<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * Result of purging the source copies after a verified migration. `$kept`
 * always equals `count($keptKeys)`: every source object that was left in
 * place because the target could not be shown to hold an equal copy (or the
 * delete itself failed). In a dry run `$deleted` counts what would go.
 */
final readonly class PurgeReport extends BaseDTO
{
    /**
     * @param  list<string>  $keptKeys
     */
    public function __construct(
        public int $deleted,
        public int $kept,
        public array $keptKeys,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        /** @var array<int, mixed> $keys */
        $keys = is_array($data['kept_keys'] ?? null) ? $data['kept_keys'] : [];
        $keptKeys = array_values(array_map(fn (mixed $key): string => (string) $key, $keys));

        return new self(
            deleted: (int) ($data['deleted'] ?? 0),
            kept: (int) ($data['kept'] ?? count($keptKeys)),
            keptKeys: $keptKeys,
        );
    }
}
