<?php

namespace Lvntr\StarterKit\Domain\Definition\Actions;

use App\Models\Definition;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Definition\Support\DefinitionRows;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;
use RuntimeException;

/**
 * Action: bring the definitions table in line with the app's seeder without
 * touching what the panel owns.
 *
 *  - System rows: inserted, updated, restored, and soft-deleted once they leave
 *    the array. A row edited in the panel keeps its label, severity and icon.
 *  - Custom rows (is_system = false) are never updated, restored or deleted.
 *  - Starter dictionaries belong to the panel from the first run on: they are
 *    inserted only while the key has no row at all. Moving an existing key from
 *    the system list to the starter list opens its rows instead.
 *
 * Item format, both lists: [value, label, order, lang, severity?, icon?, explanation?]
 */
class SyncDefinitionsAction extends BaseAction
{
    public function __construct(private readonly DefinitionService $definitions) {}

    /**
     * @param  array<string, list<array<int, mixed>>>  $system
     * @param  array<string, list<array<int, mixed>>>  $starters
     * @return int number of system rows written
     *
     * @throws RuntimeException When a system key is already a customer's list.
     */
    public function execute(array $system, array $starters = []): int
    {
        $count = DB::transaction(function () use ($system, $starters): int {
            $this->syncStarters($starters);
            $this->refuseCustomerKeys(array_keys($system));

            $rows = $this->rows($system, isSystem: true);
            $customized = $this->customizedRows(array_keys($system));

            [$kept, $plain] = collect($rows)
                ->partition(fn (array $row): bool => isset($customized[$this->identity($row['key'], $row['value'], $row['lang'])]))
                ->all();

            $shared = ['order', 'explanation', 'is_active', 'visibility', 'is_system', 'deleted_at', 'updated_at'];

            $this->upsert($plain->values()->all(), [...$shared, 'label', 'severity', 'icon']);
            $this->upsert($kept->values()->all(), $shared);

            $this->removeDropped($system);

            return count($rows);
        });

        // Upserts bypass model events.
        $this->definitions->clearCache();

        return $count;
    }

    /**
     * @param  array<string, list<array<int, mixed>>>  $starters
     */
    private function syncStarters(array $starters): void
    {
        foreach ($starters as $key => $items) {
            // withTrashed: a starter entry the customer deleted stays deleted.
            $existing = Definition::withTrashed()->where('key', $key);

            if ($existing->exists()) {
                $existing->update(['is_system' => false, 'customized_at' => null]);

                continue;
            }

            Definition::query()->insert($this->rows([$key => $items], isSystem: false));
        }
    }

    /**
     * Writing over a customer's list would replace its labels and lock it.
     *
     * @param  list<string>  $keys
     */
    private function refuseCustomerKeys(array $keys): void
    {
        $taken = Definition::query()->whereIn('key', $keys)->where('is_system', false)->distinct()->pluck('key');

        if ($taken->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'Definition list(s) managed in Settings > Definitions cannot be seeded as system lists: %s. Use another key, or set is_system = true on their rows first to take them over.',
                $taken->implode(', '),
            ));
        }
    }

    /**
     * @param  array<string, list<array<int, mixed>>>  $definitions
     * @return list<array<string, mixed>>
     */
    private function rows(array $definitions, bool $isSystem): array
    {
        $rows = [];
        $now = now();

        foreach ($definitions as $key => $items) {
            foreach ($items as $item) {
                $rows[] = [
                    'key' => $key,
                    'value' => (string) $item[0],
                    'label' => $item[1],
                    'order' => $item[2] ?? 0,
                    'lang' => $item[3] ?? 'en',
                    'severity' => $item[4] ?? null,
                    'icon' => $item[5] ?? null,
                    'explanation' => $item[6] ?? null,
                    'is_active' => true,
                    'visibility' => true,
                    'is_system' => $isSystem,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, bool>
     */
    private function customizedRows(array $keys): array
    {
        return Definition::withTrashed()
            ->whereIn('key', $keys)
            ->whereNotNull('customized_at')
            ->get(['id', 'key', 'value', 'lang'])
            ->mapWithKeys(fn (Definition $row): array => [$this->identity($row->key, $row->value, $row->lang) => true])
            ->all();
    }

    private function identity(string $key, string $value, string $lang): string
    {
        return $key."\0".$value."\0".$lang;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     */
    private function upsert(array $rows, array $columns): void
    {
        foreach (array_chunk($rows, 100) as $chunk) {
            Definition::query()->upsert($chunk, ['key', 'value', 'lang'], $columns);
        }
    }

    /**
     * Soft-delete the system rows whose key or value left the array, and the
     * languages that did. A language added in the panel is not in the array
     * either; those rows carry `customized_at` and stay.
     *
     * @param  array<string, list<array<int, mixed>>>  $system
     */
    private function removeDropped(array $system): void
    {
        DefinitionRows::whereSystem(Definition::query())->whereNotIn('key', array_keys($system))->delete();

        foreach ($system as $key => $items) {
            $languages = [];

            foreach ($items as $item) {
                $languages[(string) $item[0]][] = $item[3] ?? 'en';
            }

            $rows = static fn () => DefinitionRows::whereSystem(Definition::query())->where('key', $key);

            // Array keys turn "1" into 1; PostgreSQL compares strictly.
            $rows()->whereNotIn('value', array_map(strval(...), array_keys($languages)))->delete();

            foreach ($languages as $value => $kept) {
                $rows()->where('value', (string) $value)->whereNotIn('lang', $kept)->whereNull('customized_at')->delete();
            }
        }
    }
}
