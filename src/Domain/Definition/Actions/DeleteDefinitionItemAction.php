<?php

namespace Lvntr\StarterKit\Domain\Definition\Actions;

use App\Models\Definition;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Definition\Support\DefinitionRows;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: soft-delete a custom entry in every language. System keys refuse.
 */
class DeleteDefinitionItemAction extends BaseAction
{
    public function __construct(private readonly DefinitionService $definitions) {}

    /**
     * @throws ApiException When the entry belongs to a system key.
     */
    public function execute(Definition $definition): void
    {
        DB::transaction(function () use ($definition): void {
            $rows = DefinitionRows::lockKey($definition->key);

            if (DefinitionRows::containsSystem($rows)) {
                throw ApiException::unprocessable(__('sk-definitions.errors.system_locked'));
            }

            $rows->whereStrict('value', $definition->value)->each(static fn (Definition $row) => $row->delete());
        });

        $this->definitions->clearCache();

        if (auth()->check()) {
            activity('audit')
                ->performedOn($definition)
                ->event('deleted')
                ->withProperties(['key' => $definition->key, 'value' => $definition->value])
                ->log('Definition deleted');
        }
    }
}
