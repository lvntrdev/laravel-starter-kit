<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Facades;

use Illuminate\Support\Facades\Facade;
use Lvntr\StarterKit\Domain\Notification\NotificationTypeRegistry;

/**
 * Register the notifications a user may switch off in their profile, usually in
 * AppServiceProvider::boot():
 *
 *     NotificationTypes::register('orders', [OrderPlaced::class, OrderShipped::class], 'Orders');
 *
 * @method static void register(string $key, string|array $notifications, ?string $label = null, ?string $description = null, array $channels = ['database', 'mail'])
 * @method static bool isEmpty()
 * @method static list<array{key: string, label: string, description: string|null, channels: list<string>}> all()
 *
 * @see NotificationTypeRegistry
 */
class NotificationTypes extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return NotificationTypeRegistry::class;
    }
}
