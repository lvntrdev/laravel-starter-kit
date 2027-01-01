<?php

namespace Lvntr\StarterKit\Domain\User\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * Data Transfer Object for creating or updating a user.
 * Carries validated data from FormRequest to Action layer.
 *
 * @phpstan-consistent-constructor
 */
readonly class UserDTO extends BaseDTO
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $email,
        public ?string $password = null,
        public string $status = 'active',
        public ?string $role = null,
        public ?string $timezone = null,
        public bool $timezoneProvided = false,
    ) {}

    /**
     * Create a DTO from an array (typically from FormRequest::validated()).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new static(
            firstName: $data['first_name'],
            lastName: $data['last_name'],
            email: $data['email'],
            password: $data['password'] ?? null,
            status: $data['status'] ?? 'active',
            role: $data['role'] ?? null,
            timezone: $data['timezone'] ?? null,
            timezoneProvided: array_key_exists('timezone', $data),
        );
    }

    /**
     * Convert to array, excluding null password (for updates without password change).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'email' => $this->email,
            'status' => $this->status,
        ];

        if ($this->password !== null) {
            $data['password'] = $this->password;
        }

        if ($this->timezoneProvided) {
            $data['timezone'] = $this->timezone;
        }

        return $data;
    }
}
