<?php

namespace Lvntr\StarterKit\Domain\Setting\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * Data Transfer Object for turnstile settings.
 *
 * @phpstan-consistent-constructor
 */
readonly class TurnstileSettingsDTO extends BaseDTO implements SettingsPayload
{
    public function __construct(
        public string $enabled,
        public ?string $siteKey,
        public ?string $secretKey,
        public ?string $provider = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new static(
            enabled: $data['enabled'] ? '1' : '0',
            siteKey: $data['site_key'] ?? null,
            secretKey: $data['secret_key'] ?? null,
            provider: $data['provider'] ?? null,
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        $data = [
            'enabled' => $this->enabled,
            'site_key' => $this->siteKey,
        ];

        // Omit secret_key when blank so the existing stored value is preserved.
        if ($this->secretKey !== null && $this->secretKey !== '') {
            $data['secret_key'] = $this->secretKey;
        }

        // Omit provider when absent so the stored provider is preserved.
        if ($this->provider !== null) {
            $data['provider'] = $this->provider;
        }

        return $data;
    }
}
