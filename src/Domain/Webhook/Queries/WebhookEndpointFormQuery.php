<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Queries;

use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookDispatcher;
use Lvntr\StarterKit\Facades\WebhookEvents;
use Lvntr\StarterKit\Http\Resources\Admin\Webhook\WebhookEndpointResource;

/**
 * Query: What the endpoint form needs, for a new endpoint or an existing one.
 */
class WebhookEndpointFormQuery
{
    public function __construct(private readonly WebhookDispatcher $dispatcher) {}

    /**
     * @return array{endpoint: WebhookEndpointResource|null, events: list<array{key: string, label: string}>, queue_is_sync: bool}
     */
    public function get(?WebhookEndpoint $endpoint): array
    {
        $events = WebhookEvents::all();

        // A stored event the app no longer registers stays visible, so it can be removed.
        foreach (array_diff($endpoint->events ?? [], array_column($events, 'key')) as $key) {
            $events[] = ['key' => $key, 'label' => $key];
        }

        return [
            'endpoint' => $endpoint === null ? null : new WebhookEndpointResource($endpoint),
            'events' => $events,
            'queue_is_sync' => $this->dispatcher->isSync(),
        ];
    }
}
