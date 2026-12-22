<?php

namespace Lvntr\StarterKit\Domain\Definition\Support;

use App\Models\Definition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Shared row access for the definition actions.
 *
 * App\Models\Definition is the consumer's own file and may predate the
 * is_system / customized_at columns, so nothing here relies on its $fillable or
 * casts: columns are written with forceFill() and read through isSystem().
 */
final class DefinitionRows
{
    /** Anything not explicitly opened (false) is locked. */
    public static function isSystem(Definition $row): bool
    {
        $flag = $row->getAttribute('is_system');

        return $flag === null || (bool) $flag;
    }

    /**
     * Limit a query to the rows the code relies on.
     *
     * @param  Builder<Definition>  $query
     * @return Builder<Definition>
     */
    public static function whereSystem(Builder $query): Builder
    {
        return $query->where(static fn (Builder $q) => $q->where('is_system', true)->orWhereNull('is_system'));
    }

    /**
     * Every live row of a key, locked for the surrounding transaction.
     *
     * @return Collection<int, Definition>
     */
    public static function lockKey(string $key): Collection
    {
        return Definition::query()->where('key', $key)->orderBy('order')->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * A key is a system key as soon as one of its rows is.
     *
     * @param  Collection<int, Definition>  $rows
     */
    public static function containsSystem(Collection $rows): bool
    {
        return $rows->contains(static fn (Definition $row): bool => self::isSystem($row));
    }

    /**
     * Create or update the row of one language, bringing back a deleted one:
     * the unique index covers soft-deleted rows, so inserting next to it fails.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function write(string $key, string $value, string $lang, array $attributes): Definition
    {
        $row = Definition::withTrashed()->where(['key' => $key, 'value' => $value, 'lang' => $lang])->first()
            ?? (new Definition)->forceFill(['lang' => $lang, 'visibility' => true]);

        // Key and value too: a case-insensitive lookup may bring back another spelling.
        $row->forceFill([...$attributes, 'key' => $key, 'value' => $value, 'deleted_at' => null])->save();

        return $row;
    }
}
