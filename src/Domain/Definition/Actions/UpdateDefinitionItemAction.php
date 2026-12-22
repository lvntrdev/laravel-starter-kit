<?php

namespace Lvntr\StarterKit\Domain\Definition\Actions;

use App\Models\Definition;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Definition\DTOs\DefinitionItemDTO;
use Lvntr\StarterKit\Domain\Definition\Support\DefinitionRows;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;

/**
 * Action: edit an entry in every language at once.
 *
 * Key and value never change: other tables store the value. On a system key
 * only label, severity and icon are written — an is_active in the payload is
 * ignored — and the rows are stamped so a re-seed keeps the edit.
 */
class UpdateDefinitionItemAction extends BaseAction
{
    public function __construct(private readonly DefinitionService $definitions) {}

    public function execute(Definition $definition, DefinitionItemDTO $dto): Definition
    {
        $row = DB::transaction(function () use ($definition, $dto): Definition {
            $rows = DefinitionRows::lockKey($definition->key);
            $isSystem = DefinitionRows::containsSystem($rows);
            $siblings = $rows->whereStrict('value', $definition->value);
            $current = $siblings->first() ?? abort(404);

            $shared = [
                'severity' => $dto->severity,
                'icon' => $dto->icon,
                'customized_at' => $isSystem ? now() : null,
            ];

            if (! $isSystem) {
                $shared['is_active'] = $dto->isActive;
            }

            // Languages the panel does not list right now keep their label but
            // follow the shared fields, or the entry looks different per locale.
            foreach ($siblings as $sibling) {
                $sibling->forceFill([...$shared, 'label' => $dto->labels[$sibling->lang] ?? $sibling->label])->save();
            }

            // A language enabled after the entry was made has no row yet.
            foreach (array_diff_key($dto->labels, $siblings->keyBy('lang')->all()) as $lang => $label) {
                DefinitionRows::write($current->key, $current->value, $lang, [
                    ...$shared,
                    'label' => $label,
                    'explanation' => $current->explanation,
                    'is_active' => $shared['is_active'] ?? $current->is_active,
                    'is_system' => DefinitionRows::isSystem($current),
                    'order' => $current->order,
                ]);
            }

            return $current;
        });

        $this->definitions->clearCache();

        if (auth()->check()) {
            activity('audit')
                ->performedOn($row)
                ->event('updated')
                ->withProperties(['key' => $row->key, 'value' => $row->value])
                ->log('Definition updated');
        }

        return $row;
    }
}
