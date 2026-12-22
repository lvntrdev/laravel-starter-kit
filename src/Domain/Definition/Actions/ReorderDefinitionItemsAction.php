<?php

namespace Lvntr\StarterKit\Domain\Definition\Actions;

use App\Models\Definition;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Definition\Support\DefinitionRows;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: store a new order for every entry of a custom dictionary.
 */
class ReorderDefinitionItemsAction extends BaseAction
{
    public function __construct(private readonly DefinitionService $definitions) {}

    /**
     * @param  list<string>  $values  every value of the key, in the new order
     *
     * @throws ApiException When the key is a system key, or the list no longer
     *                      matches it (someone added or removed an entry).
     */
    public function execute(string $key, array $values): void
    {
        DB::transaction(function () use ($key, $values): void {
            $rows = DefinitionRows::lockKey($key);

            if (DefinitionRows::containsSystem($rows)) {
                throw ApiException::unprocessable(__('sk-definitions.errors.system_locked'));
            }

            $current = $rows->pluck('value')->map(strval(...))->uniqueStrict()->sort(SORT_STRING)->values()->all();
            $wanted = collect($values)->sort(SORT_STRING)->values()->all();

            if ($current === [] || $current !== $wanted) {
                throw ApiException::conflict(__('sk-definitions.errors.order_stale'));
            }

            $positions = array_flip($values);

            $rows->each(static fn (Definition $row) => $row->forceFill(['order' => $positions[$row->value]])->save());
        });

        $this->definitions->clearCache();
    }
}
