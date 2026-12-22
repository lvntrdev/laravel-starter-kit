<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Facades;

use Illuminate\Support\Facades\Facade;
use Lvntr\StarterKit\Domain\GlobalSearch\GlobalSearchRegistry;

/**
 * Register record types for the Cmd+K palette, usually in
 * AppServiceProvider::boot():
 *
 *     GlobalSearch::register('orders', 'orders.read', fn (string $term, User $user) => Order::query()
 *         ->visibleTo($user)
 *         ->where('number', 'like', "%{$term}%")
 *         ->limit(5)->get()
 *         ->map(fn (Order $order) => [
 *             'title' => $order->number,
 *             'subtitle' => $order->customer_name,
 *             'url' => route('orders.show', $order),
 *         ]), label: 'menu.orders', icon: 'pi pi-shopping-cart');
 *
 * @method static void register(string $key, ?string $permission, \Closure $search, ?string $label = null, string $icon = 'pi pi-angle-right')
 * @method static void forget(string $key)
 * @method static list<array<string, mixed>> search(string $term, \Illuminate\Contracts\Auth\Access\Authorizable $user)
 *
 * @see GlobalSearchRegistry
 */
class GlobalSearch extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return GlobalSearchRegistry::class;
    }
}
