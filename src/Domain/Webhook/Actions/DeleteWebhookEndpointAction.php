<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Actions;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;

/**
 * Action: Remove an endpoint. Its deliveries go with it (foreign key).
 */
class DeleteWebhookEndpointAction extends BaseAction
{
    public function execute(WebhookEndpoint $endpoint): void
    {
        DB::transaction(function () use ($endpoint): void {
            $endpoint->delete();

            $endpoint->audit('deleted', 'Webhook endpoint deleted');
        });
    }
}
