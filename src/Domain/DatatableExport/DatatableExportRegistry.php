<?php

namespace Lvntr\StarterKit\Domain\DatatableExport;

use App\Models\User;
use Closure;
use InvalidArgumentException;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;

/**
 * Tables whose CSV export may be prepared on the queue.
 *
 * A source is a closure that receives the user who asked for the export and
 * returns the table's DatatableQueryBuilder. The permission answers "may they
 * export this table at all"; narrowing the rows to the ones the user may see is
 * the closure's job, which is why it gets the user. The worker has no signed-in
 * user of its own, so the closure must use that argument.
 *
 * Registering an existing key replaces the source, so an app can swap or
 * forget() the kit's own `users`.
 */
class DatatableExportRegistry
{
    /** @var array<string, array{permission: string, source: Closure}> */
    private array $exports = [];

    /**
     * @param  string  $key  used in the URL, the storage path and the file name
     * @param  string  $permission  required: an export is never open to every signed-in user
     * @param  Closure(User): DatatableQueryBuilder  $source  already narrowed to what the user may see
     */
    public function register(string $key, string $permission, Closure $source): void
    {
        if (! self::isValidKey($key)) {
            throw new InvalidArgumentException("Datatable export key [{$key}] may only contain letters, digits, hyphens and underscores (100 at most).");
        }

        if (trim($permission) === '') {
            throw new InvalidArgumentException("Datatable export [{$key}] needs a permission.");
        }

        $this->exports[$key] = compact('permission', 'source');
    }

    public function forget(string $key): void
    {
        unset($this->exports[$key]);
    }

    /**
     * @return array{permission: string, source: Closure}|null
     */
    public function get(string $key): ?array
    {
        return $this->exports[$key] ?? null;
    }

    /** The key becomes a path segment, so the store checks it too. */
    public static function isValidKey(string $key): bool
    {
        // D: without it `$` also accepts a trailing newline.
        return preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $key) === 1;
    }
}
