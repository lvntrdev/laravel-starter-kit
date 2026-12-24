<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Lvntr\StarterKit\Support\Encryption\DataCrypt;

/**
 * An address that receives webhooks.
 *
 * @property int $id
 * @property string $name
 * @property string $url
 * @property string $secret plain text here, ciphertext in the database
 * @property list<string> $events
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WebhookEndpoint extends Model
{
    protected $table = 'sk_webhook_endpoints';

    protected $fillable = [
        'name',
        'url',
        'secret',
        'events',
        'is_active',
    ];

    protected $hidden = ['secret'];

    /**
     * Mirrors the column default.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** A new signing secret in the Standard Webhooks format. */
    public static function newSecret(): string
    {
        return 'whsec_'.base64_encode(random_bytes(32));
    }

    /**
     * Not the `encrypted` cast: that one uses APP_KEY, which `key:generate` replaces.
     *
     * @return Attribute<string, string>
     */
    protected function secret(): Attribute
    {
        return Attribute::make(
            get: static fn (string $value): string => DataCrypt::decryptString($value),
            set: static fn (#[\SensitiveParameter] string $value): string => DataCrypt::encryptString($value),
        );
    }

    /**
     * Records what an admin did with this endpoint. Written by hand instead of by
     * the activity-log trait, which would store the full URL and the secret.
     *
     * @param  array<string, mixed>  $properties
     */
    public function audit(string $event, string $description, array $properties = []): void
    {
        if (! auth()->check()) {
            return;
        }

        activity('audit')
            ->performedOn($this)
            ->event($event)
            ->withProperties([
                'name' => $this->name,
                // Up to the host: Slack and others put the token in the path, and the
                // audit log has more readers than this screen.
                'url' => preg_replace('~^([^:]+://[^/?#]+).*$~s', '$1', $this->url),
                'events' => $this->events,
                'is_active' => $this->is_active,
                ...$properties,
            ])
            ->log($description);
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'endpoint_id');
    }
}
