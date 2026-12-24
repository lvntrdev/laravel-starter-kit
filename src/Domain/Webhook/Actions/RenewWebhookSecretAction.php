<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Actions;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;

/**
 * Action: Replace the signing secret. The old one stops working at once, for
 * deliveries that are still waiting too.
 */
class RenewWebhookSecretAction extends BaseAction
{
    public function execute(WebhookEndpoint $endpoint): string
    {
        $secret = WebhookEndpoint::newSecret();

        // One transaction: a failing audit write must not leave a secret in place
        // that nobody has seen.
        DB::transaction(function () use ($endpoint, $secret): void {
            $endpoint->update(['secret' => $secret]);

            $endpoint->audit('updated', 'Webhook secret renewed');
        });

        return $secret;
    }
}
