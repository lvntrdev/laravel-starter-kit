<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Facades;

use Illuminate\Support\Facades\Facade;
use Lvntr\StarterKit\Domain\DatatableView\DatatableViewRegistry;

/**
 * Keep a table's saved views in the account, usually in AppServiceProvider::boot():
 *
 *     DatatableViews::register('orders', 'orders.read');
 *
 * @method static void register(string $key, string $permission)
 * @method static void forget(string $key)
 * @method static array{permission: string}|null get(string $key)
 *
 * @see DatatableViewRegistry
 */
class DatatableViews extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return DatatableViewRegistry::class;
    }
}
