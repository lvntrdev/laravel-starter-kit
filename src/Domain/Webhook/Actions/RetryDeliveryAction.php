<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Actions;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\WebhookDispatcher;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: Send a finished or lost delivery again, with the same `webhook-id`.
 */
class RetryDeliveryAction extends BaseAction
{
    public function __construct(private readonly WebhookDispatcher $dispatcher) {}

    /**
     * @throws ApiException 422 while the delivery is still waiting for its job
     */
    public function execute(WebhookDelivery $delivery): void
    {
        // The job is queued after the commit, so a failed audit entry sends nothing.
        DB::transaction(function () use ($delivery): void {
            // One conditional update, so only one of two clicks gets through.
            $reopened = WebhookDelivery::query()
                ->whereKey($delivery->getKey())
                ->retryable()
                ->update([
                    ...WebhookDelivery::NO_OUTCOME,
                    'status' => WebhookDelivery::STATUS_PENDING,
                    'attempts' => 0,
                    'run' => DB::raw('run + 1'),
                    'next_attempt_at' => null,
                ]);

            if ($reopened === 0) {
                throw ApiException::unprocessable(__('sk-webhooks.errors.already_pending'));
            }

            $this->dispatcher->dispatch($delivery->refresh());

            $delivery->endpoint->audit('updated', 'Webhook delivery retried', [
                'delivery' => $delivery->uuid,
                'event' => $delivery->event,
            ]);
        });
    }
}
