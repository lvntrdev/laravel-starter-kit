<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Queue\Concerns\ResolvesQueueRoutes;
use Lvntr\StarterKit\Domain\Webhook\Jobs\DeliverWebhookJob;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Throwable;

/**
 * Hands a stored delivery over for sending.
 */
class WebhookDispatcher
{
    use ResolvesQueueRoutes;

    /**
     * Never throws: this runs inside the request that raised the event, and on the
     * `sync` driver the whole job does as well.
     */
    public function dispatch(WebhookDelivery $delivery): void
    {
        $id = $delivery->id;
        $run = $delivery->run;

        // A worker that is faster than an open transaction would not see the row as pending.
        DB::afterCommit(static function () use ($id, $run): void {
            try {
                Bus::dispatch(self::job($id, $run));
            } catch (Throwable $e) {
                // Closed, because a row that stays pending without a job cannot be retried by hand.
                rescue(static fn () => WebhookDelivery::giveUp($id, $run, __('sk-webhooks.errors.queue_failed')));
                report($e);
            }
        });
    }

    /**
     * Whether deliveries run inside the request, where a retry cannot wait. Asks for
     * the connection the same way the bus does.
     */
    public function isSync(): bool
    {
        $connection = $this->resolveConnectionFromQueueRoute(self::job(0)) ?? config('queue.default');

        return config("queue.connections.{$connection}.driver") === 'sync';
    }

    private static function job(int $deliveryId, int $run = 0): DeliverWebhookJob
    {
        return (new DeliverWebhookJob($deliveryId, $run))->onQueue(config('starter-kit.webhooks.queue') ?: null);
    }
}
