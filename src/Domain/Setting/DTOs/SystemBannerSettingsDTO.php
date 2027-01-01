<?php

namespace Lvntr\StarterKit\Domain\Setting\DTOs;

use Illuminate\Support\Carbon;
use Lvntr\StarterKit\Domain\Setting\SystemBanner;
use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * Data Transfer Object for the announcement banner. Dates are ISO-8601 in UTC.
 */
final readonly class SystemBannerSettingsDTO extends BaseDTO implements SettingsPayload
{
    public function __construct(
        public bool $enabled,
        public ?string $message,
        public string $severity,
        public bool $dismissible,
        public ?string $startsAt,
        public ?string $endsAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            enabled: (bool) ($data['enabled'] ?? false),
            message: $data['message'] ?? null,
            severity: SystemBanner::severity($data['severity'] ?? null),
            dismissible: (bool) ($data['dismissible'] ?? true),
            startsAt: self::toUtc($data['starts_at'] ?? null),
            endsAt: self::toUtc($data['ends_at'] ?? null),
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled ? '1' : '0',
            'message' => $this->message,
            'severity' => $this->severity,
            'dismissible' => $this->dismissible ? '1' : '0',
            'starts_at' => $this->startsAt,
            'ends_at' => $this->endsAt,
        ];
    }

    /**
     * The form sends an instant with an offset; a value without one is read in
     * the display timezone.
     */
    public static function toUtc(?string $value): ?string
    {
        return blank($value) ? null : Carbon::parse($value, resolve_display_timezone())->utc()->toIso8601String();
    }
}
