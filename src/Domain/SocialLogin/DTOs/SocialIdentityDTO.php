<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * The person a provider vouched for.
 *
 * `id` is the identity. The rest only prefills the register form and labels the
 * link: an email from a provider never selects an account.
 */
final readonly class SocialIdentityDTO extends BaseDTO
{
    public function __construct(
        public string $provider,
        public string $id,
        public ?string $email,
        public string $firstName,
        public string $lastName,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            provider: $data['provider'],
            id: $data['id'],
            email: $data['email'] ?? null,
            firstName: $data['first_name'] ?? '',
            lastName: $data['last_name'] ?? '',
        );
    }

    /**
     * @return array{provider: string, id: string, email: string|null, first_name: string, last_name: string}
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'id' => $this->id,
            'email' => $this->email,
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
        ];
    }
}
