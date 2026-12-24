<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook;

use Closure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lvntr\StarterKit\Domain\Webhook\Actions\RecordWebhookEventAction;

/**
 * The events an endpoint can subscribe to, and what each of them sends.
 */
class WebhookEventRegistry
{
    /** @var array<string, array{events: list<string>, payload: Closure, label: string|null}> */
    private array $types = [];

    /** @var array<string, array<string, true>> key => event name => listening */
    private array $listening = [];

    /**
     * Registering a key again replaces it.
     *
     * @param  string  $key  stored with each endpoint and sent as `type`, so keep it stable
     * @param  string|list<string>  $events  event classes or string events (`eloquent.deleted: App\Models\User`)
     * @param  Closure  $payload  receives what a listener would; returns the `data` array, null to skip the
     *                            event, or a closure that builds the array once the transaction has committed
     * @param  string|null  $label  a translation key or plain text
     */
    public function register(string $key, string|array $events, Closure $payload, ?string $label = null): void
    {
        if (strlen($key) > 100 || preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/D', $key) !== 1) {
            throw new InvalidArgumentException("Webhook event key [{$key}] must look like `order.paid`: lowercase letters, digits and underscores in parts joined by dots, 100 characters at most.");
        }

        $events = array_map(static fn (string $event): string => ltrim($event, '\\'), (array) $events);

        $this->types[$key] = compact('events', 'payload', 'label');

        foreach ($events as $event) {
            if (isset($this->listening[$key][$event])) {
                continue;
            }

            $this->listening[$key][$event] = true;

            Event::listen($event, function (mixed ...$arguments) use ($key, $event): void {
                // A later registration of the key may have dropped this event.
                if (in_array($event, $this->types[$key]['events'], true)) {
                    (new RecordWebhookEventAction)->execute($key, $this->types[$key]['payload'], $arguments);
                }
            });
        }
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public function all(): array
    {
        return array_map(static fn (string $key, array $type): array => [
            'key' => $key,
            'label' => $type['label'] === null ? Str::headline(str_replace('.', ' ', $key)) : (string) __($type['label']),
        ], array_keys($this->types), array_values($this->types));
    }
}
