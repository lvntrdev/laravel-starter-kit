<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Facades;

use Illuminate\Support\Facades\Facade;
use Lvntr\StarterKit\Domain\DatatableImport\DatatableImportRegistry;

/**
 * Accept CSV imports into a table, usually in AppServiceProvider::boot():
 *
 *     DatatableImports::register('orders', 'orders.import', ImportOrdersAction::class);
 *
 * The action extends BaseCsvImportAction.
 *
 * @method static void register(string $key, string $permission, string $action)
 * @method static void forget(string $key)
 * @method static array{permission: string, action: string}|null get(string $key)
 *
 * @see DatatableImportRegistry
 */
class DatatableImports extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return DatatableImportRegistry::class;
    }
}
