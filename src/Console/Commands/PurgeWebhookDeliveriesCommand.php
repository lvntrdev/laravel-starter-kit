<?php

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;

class PurgeWebhookDeliveriesCommand extends Command
{
    private const CHUNK = 1000;

    protected $signature = 'webhooks:purge';

    protected $description = 'Delete webhook deliveries older than the configured retention.';

    public function handle(): int
    {
        // At least a day: a typo must not empty the table or drop rows that are still retried.
        $cutoff = now()->subDays(max(1, (int) config('starter-kit.webhooks.retention_days', 30)));
        $purged = 0;

        do {
            $deleted = WebhookDelivery::query()->where('created_at', '<', $cutoff)->limit(self::CHUNK)->delete();
            $purged += $deleted;
        } while ($deleted === self::CHUNK);

        $this->info("Purged {$purged} webhook delivery record(s).");

        return Command::SUCCESS;
    }
}
