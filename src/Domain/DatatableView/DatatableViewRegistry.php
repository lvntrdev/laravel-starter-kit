<?php

namespace Lvntr\StarterKit\Domain\DatatableView;

use InvalidArgumentException;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportRegistry;

/**
 * Tables whose saved views are kept in the account.
 *
 * The permission is the one that opens the table itself: whoever holds it sees
 * the views shared on that table, including their search text and filters.
 *
 * Registering an existing key replaces it, so an app can swap or forget() the
 * kit's own `users`.
 */
class DatatableViewRegistry
{
    /** @var array<string, array{permission: string}> */
    private array $tables = [];

    /**
     * @param  string  $key  used in the URL and stored with every view
     * @param  string  $permission  required: shared views are never open to every signed-in user
     */
    public function register(string $key, string $permission): void
    {
        if (! DatatableExportRegistry::isValidKey($key)) {
            throw new InvalidArgumentException("Datatable view key [{$key}] may only contain letters, digits, hyphens and underscores (100 at most).");
        }

        if (trim($permission) === '') {
            throw new InvalidArgumentException("Datatable views [{$key}] need a permission.");
        }

        // Most MySQL collations ignore case, so both tables would share one set of stored views.
        foreach (array_keys($this->tables) as $other) {
            if ((string) $other !== $key && strcasecmp((string) $other, $key) === 0) {
                throw new InvalidArgumentException("Datatable view key [{$key}] differs from [{$other}] only in case.");
            }
        }

        $this->tables[$key] = compact('permission');
    }

    public function forget(string $key): void
    {
        unset($this->tables[$key]);
    }

    /**
     * @return array{permission: string}|null
     */
    public function get(string $key): ?array
    {
        return $this->tables[$key] ?? null;
    }
}
