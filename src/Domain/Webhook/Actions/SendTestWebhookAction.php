<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Actions;

use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookDispatcher;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Send a `webhook.test` event to one endpoint, subscribed or not.
 */
class SendTestWebhookAction extends BaseAction
{
    public const EVENT = 'webhook.test';

    public function __construct(private readonly WebhookDispatcher $dispatcher) {}

    /**
     * @throws ApiException 422 for a disabled endpoint
     */
    public function execute(WebhookEndpoint $endpoint): WebhookDelivery
    {
        if (! $endpoint->is_active) {
            throw ApiException::unprocessable(__('sk-webhooks.errors.endpoint_disabled'));
        }

        $delivery = $endpoint->deliveries()->create([
            'event' => self::EVENT,
            'payload' => RecordWebhookEventAction::encode(self::EVENT, now('UTC')->toIso8601ZuluString(), []),
        ]);

        $this->dispatcher->dispatch($delivery);

        return $delivery;
    }
}
