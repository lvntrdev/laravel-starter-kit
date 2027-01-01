<?php

namespace Lvntr\StarterKit\Domain\Setting\DTOs;

use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;

/**
 * Data Transfer Object for storage settings.
 *
 * @phpstan-consistent-constructor
 */
readonly class StorageSettingsDTO extends BaseDTO implements SettingsPayload
{
    public function __construct(
        public ?string $mediaDisk,
        public ?string $spacesKey,
        public ?string $spacesSecret,
        public ?string $spacesRegion,
        public ?string $spacesBucket,
        public ?string $spacesEndpoint,
        public ?string $spacesUrl,
        public ?string $awsKey,
        public ?string $awsSecret,
        public ?string $awsRegion,
        public ?string $awsBucket,
        public ?string $awsUrl,
        public ?string $awsEndpoint,
        public ?string $hetznerKey = null,
        public ?string $hetznerSecret = null,
        public ?string $hetznerRegion = null,
        public ?string $hetznerBucket = null,
        public ?string $hetznerEndpoint = null,
        public ?string $hetznerUrl = null,
        public ?string $r2Key = null,
        public ?string $r2Secret = null,
        public ?string $r2Bucket = null,
        public ?string $r2Endpoint = null,
        public ?string $r2Url = null,
        /**
         * Keys the payload actually carried (snake_case). Null = every key,
         * the pre-partial-save behaviour for direct constructor callers.
         *
         * @var list<string>|null
         */
        public ?array $providedKeys = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        return new static(
            mediaDisk: $data['media_disk'] ?? null,
            spacesKey: $data['spaces_key'] ?? null,
            spacesSecret: $data['spaces_secret'] ?? null,
            spacesRegion: $data['spaces_region'] ?? null,
            spacesBucket: $data['spaces_bucket'] ?? null,
            spacesEndpoint: $data['spaces_endpoint'] ?? null,
            spacesUrl: $data['spaces_url'] ?? null,
            awsKey: $data['aws_key'] ?? null,
            awsSecret: $data['aws_secret'] ?? null,
            awsRegion: $data['aws_region'] ?? null,
            awsBucket: $data['aws_bucket'] ?? null,
            awsUrl: $data['aws_url'] ?? null,
            awsEndpoint: $data['aws_endpoint'] ?? null,
            hetznerKey: $data['hetzner_key'] ?? null,
            hetznerSecret: $data['hetzner_secret'] ?? null,
            hetznerRegion: $data['hetzner_region'] ?? null,
            hetznerBucket: $data['hetzner_bucket'] ?? null,
            hetznerEndpoint: $data['hetzner_endpoint'] ?? null,
            hetznerUrl: $data['hetzner_url'] ?? null,
            r2Key: $data['r2_key'] ?? null,
            r2Secret: $data['r2_secret'] ?? null,
            r2Bucket: $data['r2_bucket'] ?? null,
            r2Endpoint: $data['r2_endpoint'] ?? null,
            r2Url: $data['r2_url'] ?? null,
            providedKeys: array_keys($data),
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        $data = [
            'media_disk' => $this->mediaDisk,
            'spaces_key' => $this->spacesKey,
            'spaces_region' => $this->spacesRegion,
            'spaces_bucket' => $this->spacesBucket,
            'spaces_endpoint' => $this->spacesEndpoint,
            'spaces_url' => $this->spacesUrl,
            'aws_key' => $this->awsKey,
            'aws_region' => $this->awsRegion,
            'aws_bucket' => $this->awsBucket,
            'aws_url' => $this->awsUrl,
            'aws_endpoint' => $this->awsEndpoint,
            'hetzner_key' => $this->hetznerKey,
            'hetzner_region' => $this->hetznerRegion,
            'hetzner_bucket' => $this->hetznerBucket,
            'hetzner_endpoint' => $this->hetznerEndpoint,
            'hetzner_url' => $this->hetznerUrl,
            'r2_key' => $this->r2Key,
            'r2_bucket' => $this->r2Bucket,
            'r2_endpoint' => $this->r2Endpoint,
            'r2_url' => $this->r2Url,
        ];

        // Partial save (one provider tab, or a disk activation): only the keys
        // the payload carried are written, so the other providers' stored
        // values — and the active disk — stay untouched. A key sent as null
        // (a cleared field) is still written.
        if ($this->providedKeys !== null) {
            $data = array_intersect_key($data, array_flip($this->providedKeys));
        }

        // Omit secrets when blank so the existing stored values are preserved.
        if ($this->spacesSecret !== null && $this->spacesSecret !== '') {
            $data['spaces_secret'] = $this->spacesSecret;
        }

        if ($this->awsSecret !== null && $this->awsSecret !== '') {
            $data['aws_secret'] = $this->awsSecret;
        }

        if ($this->hetznerSecret !== null && $this->hetznerSecret !== '') {
            $data['hetzner_secret'] = $this->hetznerSecret;
        }

        if ($this->r2Secret !== null && $this->r2Secret !== '') {
            $data['r2_secret'] = $this->r2Secret;
        }

        return $data;
    }
}
