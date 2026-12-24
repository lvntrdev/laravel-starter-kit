<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Facades;

use Illuminate\Support\Facades\Facade;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportRegistry;

/**
 * Allow a table's CSV export to be prepared on the queue, usually in
 * AppServiceProvider::boot():
 *
 *     DatatableExports::register('orders', 'orders.export', fn (User $user) => app(OrderDatatableQuery::class)->builder($user));
 *
 * The closure runs in the worker: scope the rows with the user it receives,
 * never with auth().
 *
 * @method static void register(string $key, string $permission, \Closure $source)
 * @method static void forget(string $key)
 * @method static array{permission: string, source: \Closure}|null get(string $key)
 *
 * @see DatatableExportRegistry
 */
class DatatableExports extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return DatatableExportRegistry::class;
    }
}
