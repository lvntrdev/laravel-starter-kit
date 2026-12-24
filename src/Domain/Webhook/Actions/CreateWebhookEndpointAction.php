<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Actions;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Webhook\DTOs\WebhookEndpointDTO;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;

/**
 * Action: Add an endpoint with a new signing secret.
 */
class CreateWebhookEndpointAction extends BaseAction
{
    public function execute(WebhookEndpointDTO $dto): WebhookEndpoint
    {
        // One transaction: a failing audit write must not leave an endpoint behind
        // whose secret nobody has seen.
        return DB::transaction(function () use ($dto): WebhookEndpoint {
            $endpoint = WebhookEndpoint::query()->create([
                ...$dto->attributes(),
                'secret' => WebhookEndpoint::newSecret(),
            ]);

            $endpoint->audit('created', 'Webhook endpoint created');

            return $endpoint;
        });
    }
}
