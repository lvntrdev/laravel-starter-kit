<?php

namespace Lvntr\StarterKit\Domain\Definition\Queries;

use App\Models\Definition;
use Illuminate\Database\Eloquent\Collection;
use Lvntr\StarterKit\Domain\Definition\Support\DefinitionRows;

/**
 * Settings > Definitions listing: every key with its entries, the per-language
 * rows folded into one entry each. Inactive entries are included.
 *
 * ponytail: loads the whole table; dictionaries are lookup lists, page per key
 * if an app ever keeps thousands of entries here.
 */
class DefinitionDictionariesQuery
{
    /**
     * @return list<array{key: string, is_system: bool, items: list<array<string, mixed>>}>
     */
    public function get(): array
    {
        return Definition::query()
            ->orderBy('key')->orderBy('order')->orderBy('id')
            ->get()
            ->groupBy('key')
            ->map(fn (Collection $rows, string|int $key): array => [
                'key' => (string) $key,
                'is_system' => DefinitionRows::containsSystem($rows),
                'items' => $rows->groupBy('value')->map($this->item(...))->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Definition>  $rows  the language rows of one value
     * @return array<string, mixed>
     */
    private function item(Collection $rows): array
    {
        /** @var Definition $first */
        $first = $rows->first();

        return [
            'id' => $first->getKey(),
            'value' => (string) $first->value,
            'labels' => $rows->mapWithKeys(static fn (Definition $row): array => [$row->lang => $row->label])->all(),
            'severity' => $first->severity,
            'icon' => $first->icon,
            'is_active' => (bool) $first->is_active,
        ];
    }
}
