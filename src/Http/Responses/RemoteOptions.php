<?php

namespace Lvntr\StarterKit\Http\Responses;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Server side of `FB.select().remoteSearch(url)` and `DB.filter().remoteSearch(url)`.
 *
 *   return to_api(RemoteOptions::from(
 *       Customer::query()->visibleTo($request->user())->orderBy('name'),
 *       search: ['name', 'email'],
 *       label: 'name',
 *   ));
 *
 * `?q=` searches, `?ids[]=` labels values that are already selected. Both read the
 * SAME query, so a record the caller scoped out cannot be named through its id.
 */
class RemoteOptions
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    public const MAX_IDS = 100;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  already narrowed to what the user may see, and ordered
     * @param  list<string>  $search  columns matched against `q`
     * @param  string|Closure(TModel): string  $label  attribute name, or a callback for a composed label
     * @param  string  $value  column stored as the selected value
     * @return list<array{label: string, value: mixed}>
     */
    public static function from(Builder $query, array $search, string|Closure $label, string $value = 'id'): array
    {
        $input = request()->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'ids' => ['nullable', 'array', 'max:'.self::MAX_IDS],
            'ids.*' => ['required', 'string', 'max:255'],
        ]);

        $ids = $input['ids'] ?? null;
        $limit = $ids === null ? (int) ($input['limit'] ?? self::DEFAULT_LIMIT) : self::MAX_IDS;

        // Added as a global scope because Laravel then groups the caller's own
        // conditions: a scope ending in orWhere() would otherwise swallow this one.
        return $query
            ->withGlobalScope(self::class, static function (Builder $query) use ($ids, $value, $search, $input): void {
                $ids === null
                    ? DatatableQueryBuilder::applySearchWords($query, $search, $input['q'] ?? '')
                    : $query->whereIn($query->qualifyColumn($value), $ids);
            })
            ->limit($limit)
            ->get()
            ->map(static fn (Model $model): array => [
                'label' => (string) ($label instanceof Closure ? $label($model) : data_get($model, $label)),
                'value' => data_get($model, $value),
            ])
            ->values()
            ->all();
    }
}
