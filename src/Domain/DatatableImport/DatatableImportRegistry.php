<?php

namespace Lvntr\StarterKit\Domain\DatatableImport;

use InvalidArgumentException;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportRegistry;

/**
 * Tables that accept a CSV import.
 *
 * The permission answers "may they import into this table at all"; the action
 * can ask for more in authorize(). The action is kept as a class name and
 * resolved from the container on use, so an app may bind its own.
 *
 * Registering an existing key replaces the import, so an app can swap or
 * forget() the kit's own `users`.
 */
class DatatableImportRegistry
{
    /** @var array<string, array{permission: string, action: string}> */
    private array $imports = [];

    /**
     * @param  string  $key  used in the URL and the template's file name
     * @param  string  $permission  required: an import is never open to every signed-in user
     * @param  string  $action  class name of a BaseCsvImportAction
     */
    public function register(string $key, string $permission, string $action): void
    {
        if (! DatatableExportRegistry::isValidKey($key)) {
            throw new InvalidArgumentException("Datatable import key [{$key}] may only contain letters, digits, hyphens and underscores (100 at most).");
        }

        if (trim($permission) === '') {
            throw new InvalidArgumentException("Datatable import [{$key}] needs a permission.");
        }

        $this->imports[$key] = compact('permission', 'action');
    }

    public function forget(string $key): void
    {
        unset($this->imports[$key]);
    }

    /**
     * @return array{permission: string, action: string}|null
     */
    public function get(string $key): ?array
    {
        return $this->imports[$key] ?? null;
    }
}
