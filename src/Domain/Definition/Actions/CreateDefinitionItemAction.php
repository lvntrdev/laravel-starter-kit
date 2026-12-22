<?php

namespace Lvntr\StarterKit\Domain\Definition\Actions;

use App\Models\Definition;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lvntr\StarterKit\Domain\Definition\DTOs\DefinitionItemDTO;
use Lvntr\StarterKit\Domain\Definition\Support\DefinitionRows;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: add an entry to a custom dictionary, creating the dictionary when the
 * key is new. A key the code relies on takes no new entries.
 */
class CreateDefinitionItemAction extends BaseAction
{
    public function __construct(private readonly DefinitionService $definitions) {}

    /**
     * @throws ApiException When the key is a system key.
     * @throws ValidationException When the value already exists under the key.
     */
    public function execute(DefinitionItemDTO $dto): Definition
    {
        $value = (string) $dto->value;

        $row = DB::transaction(function () use ($dto, $value): Definition {
            $rows = DefinitionRows::lockKey((string) $dto->key);

            if (DefinitionRows::containsSystem($rows)) {
                throw ApiException::unprocessable(__('sk-definitions.errors.system_locked'));
            }

            // A case-insensitive collation matches "Department" to "department":
            // keep the spelling that is already stored, or one dictionary splits.
            $key = (string) ($rows->first()->key ?? $dto->key);

            if (Definition::query()->where('key', $key)->where('value', $value)->exists()) {
                throw ValidationException::withMessages(['value' => __('sk-definitions.errors.value_exists')]);
            }

            $order = $rows->isEmpty() ? 0 : (int) $rows->max('order') + 1;
            $written = null;

            foreach ($dto->labels as $lang => $label) {
                $written = DefinitionRows::write($key, $value, $lang, [
                    'label' => $label,
                    'severity' => $dto->severity,
                    'icon' => $dto->icon,
                    'explanation' => null,
                    'is_active' => $dto->isActive,
                    'is_system' => false,
                    'customized_at' => null,
                    'order' => $order,
                ]);
            }

            return $written ?? throw ApiException::unprocessable();
        });

        $this->definitions->clearCache();

        if (auth()->check()) {
            activity('audit')
                ->performedOn($row)
                ->event('created')
                ->withProperties(['key' => $row->key, 'value' => $row->value])
                ->log('Definition created');
        }

        return $row;
    }
}
