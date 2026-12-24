<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * An endpoint as the panel edits it. The signing secret is not part of it: the
 * kit makes it.
 */
final readonly class WebhookEndpointDTO extends BaseDTO
{
    /**
     * @param  list<string>  $events
     */
    public function __construct(
        public string $name,
        public string $url,
        public array $events,
        public bool $isActive,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            name: $data['name'],
            url: $data['url'],
            events: array_values(array_unique($data['events'])),
            isActive: (bool) $data['is_active'],
        );
    }

    /**
     * @return array{name: string, url: string, events: list<string>, is_active: bool}
     */
    public function attributes(): array
    {
        return [
            'name' => $this->name,
            'url' => $this->url,
            'events' => $this->events,
            'is_active' => $this->isActive,
        ];
    }
}
