<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Actions;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Webhook\DTOs\WebhookEndpointDTO;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;

/**
 * Action: Change an endpoint. The signing secret stays as it is.
 *
 * Disabling it closes what is still waiting, so enabling it again sends nothing old.
 */
class UpdateWebhookEndpointAction extends BaseAction
{
    public function execute(WebhookEndpoint $endpoint, WebhookEndpointDTO $dto): void
    {
        DB::transaction(function () use ($endpoint, $dto): void {
            $endpoint->update($dto->attributes());

            if (! $endpoint->is_active) {
                $endpoint->deliveries()->waiting()->update([
                    'status' => WebhookDelivery::STATUS_FAILED,
                    'error' => __('sk-webhooks.errors.endpoint_disabled'),
                    'next_attempt_at' => null,
                ]);
            }

            if ($endpoint->wasChanged()) {
                $endpoint->audit('updated', 'Webhook endpoint updated');
            }
        });
    }
}
