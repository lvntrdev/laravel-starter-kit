<?php

namespace Lvntr\StarterKit\Domain\Notification;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Notifications a user may switch off per channel in their profile.
 *
 * An allowlist: a notification that is not registered here, or a channel its
 * registration leaves out, is always sent. A password reset or verification
 * mail can therefore never be muted by accident.
 */
class NotificationTypeRegistry
{
    /** The panel (bell) and e-mail. */
    public const CHANNELS = ['database', 'mail'];

    /** @var array<string, array{label: string|null, description: string|null, channels: list<string>}> */
    private array $types = [];

    /** @var array<class-string, string> notification class => type key */
    private array $classes = [];

    /**
     * @param  string  $key  stored with the user's choice, so keep it stable
     * @param  class-string|list<class-string>  $notifications  the classes this row of the matrix covers
     * @param  string|null  $label  a translation key or plain text
     * @param  string|null  $description  a translation key or plain text
     * @param  list<string>  $channels  the channels the user may switch off
     */
    public function register(
        string $key,
        string|array $notifications,
        ?string $label = null,
        ?string $description = null,
        array $channels = self::CHANNELS,
    ): void {
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $key) !== 1) {
            throw new InvalidArgumentException("Notification type key [{$key}] may only contain letters, digits, hyphens and underscores.");
        }

        if ($channels === [] || array_diff($channels, self::CHANNELS) !== []) {
            throw new InvalidArgumentException("Notification type [{$key}] supports the channels: ".implode(', ', self::CHANNELS).'.');
        }

        $this->types[$key] = compact('label', 'description', 'channels');

        foreach ((array) $notifications as $class) {
            $this->classes[$class] = $key;
        }
    }

    public function isEmpty(): bool
    {
        return $this->types === [];
    }

    /**
     * @return list<array{key: string, label: string, description: string|null, channels: list<string>}>
     */
    public function all(): array
    {
        return array_map(static fn (string $key, array $type): array => [
            'key' => $key,
            'label' => $type['label'] === null ? Str::headline($key) : (string) __($type['label']),
            'description' => $type['description'] === null ? null : (string) __($type['description']),
            'channels' => $type['channels'],
        ], array_keys($this->types), array_values($this->types));
    }

    /**
     * The type key when the user may switch this notification off on this
     * channel, null otherwise. The live push is the panel notification arriving
     * early, so `broadcast` follows the panel choice.
     *
     * @return array{type: string, channel: string}|null
     */
    public function controls(object $notification, string $channel): ?array
    {
        $type = $this->classes[$notification::class] ?? null;
        $channel = $channel === 'broadcast' ? 'database' : $channel;

        return $type !== null && in_array($channel, $this->types[$type]['channels'], true)
            ? compact('type', 'channel')
            : null;
    }
}
