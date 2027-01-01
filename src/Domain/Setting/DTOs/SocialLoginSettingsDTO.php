<?php

namespace Lvntr\StarterKit\Domain\Setting\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;

/**
 * Data Transfer Object for social login settings.
 */
final readonly class SocialLoginSettingsDTO extends BaseDTO implements SettingsPayload
{
    /**
     * @param  array<string, array{enabled: string, client_id: string|null, client_secret: string|null}>  $providers  provider key => values
     */
    public function __construct(
        public array $providers,
        public ?string $microsoftTenant,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $providers = [];

        foreach (SocialProviders::keys() as $key) {
            $providers[$key] = [
                'enabled' => $data["{$key}_enabled"] ? '1' : '0',
                'client_id' => $data["{$key}_client_id"] ?? null,
                'client_secret' => $data["{$key}_client_secret"] ?? null,
            ];
        }

        return new self(
            providers: $providers,
            microsoftTenant: $data['microsoft_tenant'] ?? null,
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        $data = ['microsoft_tenant' => $this->microsoftTenant];

        foreach ($this->providers as $key => $provider) {
            $data["{$key}_enabled"] = $provider['enabled'];
            $data["{$key}_client_id"] = $provider['client_id'];

            // Omit a blank secret so the existing stored value is preserved.
            if ($provider['client_secret'] !== null && $provider['client_secret'] !== '') {
                $data["{$key}_client_secret"] = $provider['client_secret'];
            }
        }

        return $data;
    }
}
