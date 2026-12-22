<?php

namespace Lvntr\StarterKit\Domain\Definition\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * One dictionary entry as the panel edits it: a (key, value) pair with a label
 * per interface language. Stored as one `definitions` row per language.
 */
final readonly class DefinitionItemDTO extends BaseDTO
{
    /**
     * @param  array<string, string>  $labels  locale => label
     */
    public function __construct(
        public array $labels,
        public ?string $severity = null,
        public ?string $icon = null,
        public bool $isActive = true,
        public ?string $key = null,
        public ?string $value = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            labels: array_map(strval(...), $data['labels']),
            severity: $data['severity'] ?? null,
            icon: $data['icon'] ?? null,
            isActive: (bool) ($data['is_active'] ?? true),
            key: $data['key'] ?? null,
            value: isset($data['value']) ? (string) $data['value'] : null,
        );
    }
}
