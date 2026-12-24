<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Facades;

use Illuminate\Support\Facades\Facade;
use Lvntr\StarterKit\Domain\Webhook\WebhookEventRegistry;

/**
 * Register the events a webhook endpoint can subscribe to, usually in
 * AppServiceProvider::boot():
 *
 *     WebhookEvents::register('order.paid', OrderPaid::class, fn (OrderPaid $event) => ['id' => $event->order->id], 'Order paid');
 *
 * @method static void register(string $key, string|array $events, \Closure $payload, ?string $label = null)
 * @method static list<array{key: string, label: string}> all()
 *
 * @see WebhookEventRegistry
 */
class WebhookEvents extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return WebhookEventRegistry::class;
    }
}
