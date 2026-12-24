<?php

namespace Lvntr\StarterKit\Http\Responses;

use Carbon\Carbon;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use LogicException;
use Lvntr\StarterKit\Exceptions\ApiException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\QueryBuilderRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fluent wrapper around Spatie QueryBuilder for DataTable endpoints.
 *
 * Eliminates repetitive filter/sort/search setup per resource.
 * Produces the exact JSON shape that the <DataTable> Vue component expects.
 *
 * Usage:
 *   return DatatableQueryBuilder::for(User::class)
 *       ->searchable(['name', 'email'])
 *       ->sortable(['id', 'name', 'email', 'status', 'created_at'])
 *       ->filterable(['status'])
 *       ->columns([
 *           ['key' => 'name', 'locked' => true],
 *           'email',
 *           ['key' => 'created_at', 'visible' => false],
 *       ])
 *       ->defaultSort('-created_at')
 *       ->response();
 */
class DatatableQueryBuilder
{
    /** Rows loaded and written per step of a CSV export. */
    private const EXPORT_CHUNK_SIZE = 500;

    /** @var class-string<Model>|Builder<covariant Model> */
    private string|Builder $subject;

    /** @var string[] */
    private array $searchFields = [];

    /** @var array<string|AllowedSort> */
    private array $sortFields = [];

    /** @var array<string|AllowedFilter> */
    private array $filterFields = [];

    private string $defaultSortField = '-created_at';

    /** @var array<int, array{key: string, label?: string, sortable?: bool, visible?: bool, locked?: bool, definition?: string}> */
    private array $columns = [];

    /** @var string[] Row keys always kept when the payload is shaped per column. */
    private array $alwaysInclude = ['id'];

    /** @var string[] */
    private array $withRelations = [];

    private int $defaultPerPage;

    /** @var array<string, string> Definition labels resolved during the current export. */
    private array $definitionLabels = [];

    /** @var class-string<JsonResource>|null */
    private ?string $resourceClass = null;

    private function __construct(string|Builder $subject)
    {
        $this->subject = $subject;
        $this->defaultPerPage = (int) (config('starter-kit.datatable.default_per_page') ?? 10);
    }

    /**
     * @param  class-string<Model>|Builder<covariant Model>  $subject
     */
    public static function for(string|Builder $subject): self
    {
        return new self($subject);
    }

    /**
     * Columns that are searchable via filter[search].
     *
     * Semantics: the search value is split by whitespace into words; each word
     * must match at least one of the given columns (LIKE '%word%', OR across
     * columns) AND all words must match (AND across words). So a query like
     * `filter[search]=john doe` against `['name', 'email']` matches rows where
     * every word appears in at least one of name/email. Wildcards `%` and `_`
     * in the search value are escaped.
     *
     * @param  string[]  $fields
     */
    public function searchable(array $fields): static
    {
        $this->searchFields = $fields;

        return $this;
    }

    /**
     * Columns allowed for sorting via ?sort=name or ?sort=-name.
     *
     * @param  array<string|AllowedSort>  $fields
     */
    public function sortable(array $fields): static
    {
        $this->sortFields = $fields;

        return $this;
    }

    /**
     * Columns allowed for filtering via ?filter[status]=active.
     *
     * @param  array<string|AllowedFilter>  $fields
     */
    public function filterable(array $fields): static
    {
        $this->filterFields = $fields;

        return $this;
    }

    /**
     * Create inclusive local-calendar date filters for a UTC datetime column.
     *
     * @return list<AllowedFilter>
     */
    public static function dateRangeFilters(string $column): array
    {
        return [
            AllowedFilter::callback("{$column}_from", function (Builder $query, mixed $value) use ($column): void {
                self::applyCalendarDateRange($query, $column, from: $value);
            }),
            AllowedFilter::callback("{$column}_to", function (Builder $query, mixed $value) use ($column): void {
                self::applyCalendarDateRange($query, $column, to: $value);
            }),
        ];
    }

    /**
     * Apply the inclusive local-calendar date predicate for a UTC datetime column.
     *
     * SINGLE SOURCE OF TRUTH for the date-range semantics: the datatable's
     * dateRangeFilters() closures AND the cross-page bulk selection queries both
     * go through here, so the visible set and the bulk set can never diverge on
     * timezone/DST boundaries. Bounds are resolved in the user's display
     * timezone: `from` is >= local start-of-day, `to` is < local start of the
     * NEXT day (so the `to` day itself is included).
     *
     * A value that is not a valid `Y-m-d` calendar date is ignored — exactly as
     * the datatable ignores it — rather than raising an error.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function applyCalendarDateRange(Builder $query, string $column, mixed $from = null, mixed $to = null): void
    {
        $fromDate = self::parseCalendarDate($from);

        if ($fromDate !== null) {
            $query->where($column, '>=', $fromDate->startOfDay()->utc());
        }

        $toDate = self::parseCalendarDate($to);

        if ($toDate !== null) {
            $query->where($column, '<', $toDate->startOfDay()->addDay()->utc());
        }
    }

    /**
     * Apply the word-search predicate: every whitespace-separated word must
     * match at least one of the given columns (LIKE, wildcards escaped).
     *
     * SINGLE SOURCE OF TRUTH for the search semantics: the datatable's `search`
     * filter callback AND the cross-page bulk selection queries both go through
     * here, so the visible set and the bulk set can never diverge on how a
     * value is split, escaped or coerced.
     *
     * Spatie's QueryBuilderRequest::getFilterValue() hands the table's callback
     * a boolean for the literal strings `true` / `false` (not the text the user
     * typed), so a bool is accepted and applied exactly as the table always has:
     * `true` searches "1", `false` searches nothing. The same method also
     * EXPLODES the value on the filter array delimiter (`,` by default), so a
     * search such as "Acar, Levent" reaches the table's callback as an array
     * — it used to fail with a TypeError (HTTP 500). The parts are re-joined
     * with the same delimiter, which restores the text the user typed
     * losslessly; the bulk side applies that raw text from the snapshot, so
     * both sides end up with the same predicate.
     *
     * @param  Builder<covariant Model>  $query
     * @param  list<string>  $fields
     * @param  string|bool|array<int|string, mixed>  $value
     */
    public static function applySearchWords(Builder $query, array $fields, string|bool|array $value): void
    {
        if (is_array($value)) {
            $value = implode(QueryBuilderRequest::getFilterArrayValueDelimiter(), Arr::flatten($value));
        }

        // Not a bare array_filter(): it would also drop the word "0".
        $words = array_filter(explode(' ', trim((string) $value)), static fn (string $word): bool => $word !== '');

        $query->where(function (Builder $outer) use ($words, $fields): void {
            foreach ($words as $word) {
                $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $word);
                $outer->where(function (Builder $inner) use ($escaped, $fields): void {
                    foreach ($fields as $field) {
                        $inner->orWhere($field, 'like', '%'.$escaped.'%');
                    }
                });
            }
        });
    }

    /**
     * Declare the column list the table offers (column visibility menu).
     *
     * Each entry is a key string or an array: ['key' => 'email', 'label' => 'sk-common.email',
     * 'sortable' => true, 'visible' => false, 'locked' => true]. The list is sent to the
     * frontend as `columns` meta — including columns hidden by default — and enables payload
     * shaping: when the request carries ?columns=key1,key2 only those columns' data (plus
     * alwaysInclude() keys) is returned per row.
     *
     * @param  array<int, string|array{key: string, label?: string, sortable?: bool, visible?: bool, locked?: bool, definition?: string}>  $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = array_map(
            fn (string|array $column) => is_string($column) ? ['key' => $column] : $column,
            array_values($columns),
        );

        return $this;
    }

    /**
     * Row keys always kept when shaping the payload to the requested columns —
     * fields that row actions/handlers need regardless of visibility. Default: ['id'].
     *
     * @param  string[]  $keys
     */
    public function alwaysInclude(array $keys): static
    {
        $this->alwaysInclude = array_values(array_unique(['id', ...$keys]));

        return $this;
    }

    /**
     * Default sort when no ?sort param is present. Prefix with - for desc.
     */
    public function defaultSort(string $field): static
    {
        $this->defaultSortField = $field;

        return $this;
    }

    /**
     * Eager-load relations.
     *
     * @param  string[]  $relations
     */
    public function with(array $relations): static
    {
        $this->withRelations = $relations;

        return $this;
    }

    /**
     * Wrap each item with the given JsonResource.
     *
     * @param  class-string<JsonResource>  $resourceClass
     */
    public function resource(string $resourceClass): static
    {
        $this->resourceClass = $resourceClass;

        return $this;
    }

    /**
     * Default per-page count.
     */
    public function perPage(int $perPage): static
    {
        $this->defaultPerPage = $perPage;

        return $this;
    }

    /**
     * Build the Spatie QueryBuilder and return an ApiResponse
     * in the shape the DataTable component expects.
     */
    public function response(): ApiResponse
    {
        $query = $this->buildQuery();

        $maxPerPage = (int) (config('starter-kit.datatable.max_per_page') ?? 100);
        $perPage = min($maxPerPage, max(1, (int) request()->input('per_page', $this->defaultPerPage)));
        $paginator = $query->paginate($perPage)->withQueryString();

        $items = $this->resourceClass
            ? $this->resourceClass::collection($paginator->getCollection())->resolve()
            : $paginator->items();

        $payload = [
            'data' => $this->columns !== [] ? $this->shapeItems($items) : $items,
            'total' => $paginator->total(),
            'export_max_rows' => $this->exportMaxRows(),
            'export_queued_max_rows' => $this->exportQueuedMaxRows(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];

        if ($this->columns !== []) {
            $payload['columns'] = $this->columnsMeta();
        }

        return ApiResponse::success($payload);
    }

    /**
     * Stream the table's current result set as a CSV download.
     *
     * Same filter/search/sort/with() semantics as response() — the query is built by
     * buildQuery(). Columns follow the table's selection, fail-closed like shapeItems():
     * no ?columns → declared columns not marked `visible => false`; ?columns present →
     * requested ∩ declared keys in requested order. `id` is always the first column
     * (the table shows it via idColumn, which the server cannot see) unless a declared
     * column already is `id`.
     *
     * Everything that can fail (missing columns(), invalid sort/filter, the row cap,
     * the audit write) runs BEFORE the response is returned, so it surfaces as a normal
     * error response instead of a truncated 200 download.
     *
     * @throws LogicException when columns() was never configured
     * @throws ApiException 422 when the result exceeds `starter-kit.datatable.export_max_rows`
     */
    public function export(string $basename): StreamedResponse
    {
        $export = $this->prepareExport($basename, $this->exportMaxRows());

        $filename = "{$basename}-".now($export['timezone'])->format('Y-m-d_His').'.csv';

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');

            $this->writeExport($out, $export);

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Write the same CSV as export() to an open stream, for the queued export job.
     *
     * Reads the current request exactly like export() does, but is capped by
     * `starter-kit.datatable.export_queued_max_rows`. The stream stays open and is
     * not rewound: it belongs to the caller.
     *
     * @internal
     *
     * @param  resource  $stream
     * @param  (Closure(): mixed)|null  $afterChunk  runs after every written chunk
     * @return int number of rows written; below the audit entry's `rows` when some were deleted meanwhile
     *
     * @throws LogicException when columns() was never configured
     * @throws ApiException 422 when the result exceeds the queued cap
     */
    public function exportTo($stream, string $basename, ?Closure $afterChunk = null): int
    {
        $export = $this->prepareExport($basename, $this->exportQueuedMaxRows(), ['queued' => true]);

        return $this->writeExport($stream, $export, $afterChunk);
    }

    /**
     * Fail now, in the request, on what would otherwise only fail in the export job:
     * an invalid filter/sort or a result above the queued cap. Writes no audit entry —
     * exportTo() does, once the export really runs.
     *
     * @internal
     *
     * @throws ApiException 422 when the result exceeds `starter-kit.datatable.export_queued_max_rows`
     */
    public function assertQueueable(): void
    {
        // The count paginate() uses, so it agrees with the `total` the table shows.
        $count = $this->buildQuery()->getEloquentBuilder()->toBase()->getCountForPagination();

        $this->assertExportSize($count, $this->exportQueuedMaxRows());
    }

    /**
     * Everything of an export that can fail, up to and including the audit entry.
     *
     * @param  array<string, mixed>  $auditProperties  added to the audit entry
     * @return array{query: Builder<covariant Model>, keyColumn: string, ids: array<int, mixed>, columns: list<array{key: string, label?: string, sortable?: bool, visible?: bool, locked?: bool, definition?: string}>, headers: list<string>, delimiter: string, timezone: string}
     */
    private function prepareExport(string $basename, int $max, array $auditProperties = []): array
    {
        if ($this->columns === []) {
            throw new LogicException('DatatableQueryBuilder::export() requires columns() to be configured.');
        }

        $query = $this->buildQuery()->getEloquentBuilder();
        $keyColumn = $query->getModel()->getQualifiedKeyName();

        // Tie-breaker AFTER the Spatie sort, so the key list below has one fixed
        // order even over a non-unique sort (default -created_at).
        $query->orderBy($keyColumn);

        // Freeze the exported set up front: the ordered key list is read ONCE and
        // the rows are then loaded by key, chunk by chunk. Offset paging (lazy())
        // would shift under concurrent inserts/deletes and duplicate or skip rows.
        $ids = (clone $query)->toBase()->limit($max + 1)->pluck($keyColumn)->all();
        $count = count($ids);

        $this->assertExportSize($count, $max);

        $this->definitionLabels = [];

        $columns = $this->exportColumns();
        $headers = array_map(fn (array $column) => $this->exportHeader($column), $columns);
        $delimiter = $this->exportDelimiter();
        $timezone = resolve_display_timezone();

        activity('audit')
            ->causedBy(auth()->user())
            ->event('export')
            ->withProperties([
                'resource' => $basename,
                'rows' => $count,
                'filters' => request()->input('filter', []),
                'columns' => array_column($columns, 'key'),
                ...$auditProperties,
            ])
            ->log('datatable.export');

        return [
            'query' => $query,
            'keyColumn' => $keyColumn,
            'ids' => $ids,
            'columns' => $columns,
            'headers' => $headers,
            'delimiter' => $delimiter,
            'timezone' => $timezone,
        ];
    }

    /**
     * Write BOM, header and rows of a prepared export. Leaves the stream open.
     *
     * @param  resource  $stream
     * @param  array{query: Builder<covariant Model>, keyColumn: string, ids: array<int, mixed>, columns: list<array{key: string, label?: string, sortable?: bool, visible?: bool, locked?: bool, definition?: string}>, headers: list<string>, delimiter: string, timezone: string}  $export
     * @param  (Closure(): mixed)|null  $afterChunk
     */
    private function writeExport($stream, array $export, ?Closure $afterChunk = null): int
    {
        $written = 0;
        ['query' => $query, 'keyColumn' => $keyColumn, 'columns' => $columns, 'delimiter' => $delimiter, 'timezone' => $timezone] = $export;

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $export['headers'], $delimiter, '"', '');

        foreach (array_chunk($export['ids'], self::EXPORT_CHUNK_SIZE) as $chunk) {
            // Rows deleted since the key list was read simply drop out; the rest
            // keep the key list's order regardless of what changed meanwhile.
            $position = array_flip(array_map('strval', $chunk));
            $models = (clone $query)->whereIn($keyColumn, $chunk)->get()
                ->sortBy(fn (Model $model) => $position[(string) $model->getKey()] ?? PHP_INT_MAX)
                ->values();
            $items = $this->resourceClass
                ? $this->resourceClass::collection($models)->resolve()
                : $models->map(fn (Model $item) => $item->toArray())->all();

            // JSON round-trip = exactly what the table receives: nested resources,
            // enums and Arrayable values become plain arrays/scalars. Dates become
            // ISO strings, which exportScalar() renders in the display timezone.
            $items = (array) json_decode((string) json_encode($items, JSON_INVALID_UTF8_SUBSTITUTE), true);

            foreach ($items as $row) {
                $cells = array_map(
                    fn (array $column) => $this->exportCell(data_get($row, $column['key']), $column, $timezone),
                    $columns,
                );

                fputcsv($stream, $cells, $delimiter, '"', '');
                $written++;
            }

            if ($afterChunk !== null) {
                $afterChunk();
            }
        }

        return $written;
    }

    private function assertExportSize(int $count, int $max): void
    {
        if ($count > $max) {
            throw ApiException::unprocessable(__('sk-datatable.export_limit_exceeded', ['max' => $max]));
        }
    }

    private function exportMaxRows(): int
    {
        return (int) (config('starter-kit.datatable.export_max_rows') ?? 10000);
    }

    private function exportQueuedMaxRows(): int
    {
        return (int) (config('starter-kit.datatable.export_queued_max_rows') ?? 100000);
    }

    /**
     * fputcsv() needs a single-byte separator; anything else falls back to `,`.
     */
    private function exportDelimiter(): string
    {
        $delimiter = (string) (config('starter-kit.datatable.export_delimiter') ?? ',');

        return strlen($delimiter) === 1 ? $delimiter : ',';
    }

    /**
     * Columns written to the CSV, in output order. Never an undeclared key.
     *
     * @return list<array{key: string, label?: string, sortable?: bool, visible?: bool, locked?: bool, definition?: string}>
     */
    private function exportColumns(): array
    {
        $declared = [];

        foreach ($this->columns as $column) {
            $declared[$column['key']] = $column;
        }

        if (request()->has('columns')) {
            $requested = $this->requestedColumns();
            $selected = array_values(array_map(
                fn (string $key) => $declared[$key],
                array_filter($requested, fn (string $key) => isset($declared[$key])),
            ));
        } else {
            $selected = array_values(array_filter(
                $this->columns,
                fn (array $column) => ($column['visible'] ?? true) !== false,
            ));
        }

        if (! isset($declared['id'])) {
            array_unshift($selected, ['key' => 'id', 'label' => 'ID']);
        }

        return $selected;
    }

    /**
     * @param  array{key: string, label?: string}  $column
     */
    private function exportHeader(array $column): string
    {
        if (isset($column['label']) && $column['label'] !== '') {
            return (string) __($column['label']);
        }

        // is_string(): a key such as `placeholder` resolves to a translation group (array).
        $translated = __('sk-common.'.$column['key']);

        return Lang::has('sk-common.'.$column['key']) && is_string($translated)
            ? $translated
            : Str::headline(str_replace(['.*.', '.'], '_', $column['key']));
    }

    /**
     * Normalise one cell to a CSV-safe string.
     *
     * @param  array{key: string, definition?: string}  $column
     */
    private function exportCell(mixed $value, array $column, string $timezone): string
    {
        if (isset($column['definition']) && (is_string($value) || is_int($value))) {
            // Memoized per export: definitionLabel() hits the cache store on every call.
            $value = $this->definitionLabels[$column['definition']."\0".$value]
                ??= definitionLabel($column['definition'], $value) ?? (string) $value;
        }

        // A list is joined from its top-level scalars only; a list of objects
        // (e.g. roles) is exported via a wildcard key such as `roles.*.name`.
        $cell = is_array($value)
            ? implode(', ', array_map(
                fn (mixed $item) => $this->exportScalar($item, $timezone),
                array_filter($value, fn (mixed $item) => is_scalar($item)),
            ))
            : $this->exportScalar($value, $timezone);

        // Formula-injection guard (CSV opened in a spreadsheet). Numeric values
        // such as "-5" are data, not formulas, and stay untouched.
        if ($cell !== '' && ! is_numeric($cell) && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
            $cell = "'".$cell;
        }

        return $cell;
    }

    private function exportScalar(mixed $value, string $timezone): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->setTimezone($timezone)->format('Y-m-d H:i:s');
        }

        if (is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value, $match) === 1) {
            $date = Carbon::parse($value);

            // An offset string (to_api_date()) is already in the display timezone.
            // A `Z` string is Eloquent's UTC serialisation (toArray() without a
            // resource) — convert that one, or the file would show UTC wall-clock.
            if ($match[1] === 'Z') {
                $date = $date->setTimezone($timezone);
            }

            return $date->format('Y-m-d H:i:s');
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Column meta sent to the frontend column menu (null entries dropped per column).
     *
     * @return array<int, array<string, string|bool>>
     */
    private function columnsMeta(): array
    {
        return array_map(
            fn (array $column) => array_filter([
                'key' => $column['key'],
                'label' => $column['label'] ?? null,
                'sortable' => $column['sortable'] ?? null,
                'visible' => $column['visible'] ?? null,
                'locked' => $column['locked'] ?? null,
            ], fn ($value) => $value !== null),
            $this->columns,
        );
    }

    /**
     * Shape each row down to the requested ?columns selection (+ alwaysInclude keys).
     * Fail-closed: the full row is only returned when the request carries no `columns`
     * parameter at all. Once the parameter is present — empty, unknown-only, or
     * partially valid — every row is reduced to alwaysInclude() keys plus whichever
     * requested keys are valid (possibly none), never the full row.
     * Dot keys (e.g. role.name) keep their top-level segment.
     *
     * @param  array<int, mixed>  $items
     * @return array<int, mixed>
     */
    private function shapeItems(array $items): array
    {
        if (! request()->has('columns')) {
            return $items;
        }

        $requested = $this->requestedColumns();

        $allowed = array_column($this->columns, 'key');
        $selected = array_values(array_intersect($requested, $allowed));

        $keep = array_flip(array_unique([
            ...$this->alwaysInclude,
            ...array_map(fn (string $key) => explode('.', $key)[0], $selected),
        ]));

        return array_map(function ($item) use ($keep) {
            $row = $item instanceof Arrayable ? $item->toArray() : (array) $item;

            return array_intersect_key($row, $keep);
        }, $items);
    }

    /**
     * Build the underlying Spatie QueryBuilder with all allowed filters/sorts.
     */
    private function buildQuery(): QueryBuilder
    {
        $allowedFilters = $this->buildAllowedFilters();
        $allowedSorts = array_map(
            fn (string|AllowedSort $field) => $field instanceof AllowedSort ? $field : AllowedSort::field($field),
            $this->sortFields,
        );

        $query = QueryBuilder::for($this->subject)
            ->allowedFilters($allowedFilters)
            ->allowedSorts($allowedSorts)
            ->defaultSort($this->defaultSortField);

        if ($this->withRelations) {
            $query->with($this->withRelations);
        }

        return $query;
    }

    /**
     * Merge search filter + exact filters into a single allowed list.
     *
     * @return array<AllowedFilter>
     */
    private function buildAllowedFilters(): array
    {
        $filters = [];

        if ($this->searchFields) {
            $filters[] = AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                self::applySearchWords($query, $this->searchFields, $value);
            });
        }

        foreach ($this->filterFields as $field) {
            if ($field instanceof AllowedFilter) {
                $filters[] = $field;
            } else {
                $filters[] = AllowedFilter::exact($field);
            }
        }

        return $filters;
    }

    private static function parseCalendarDate(mixed $value): ?Carbon
    {
        if (! is_string($value)
            || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return Carbon::parse($value, resolve_display_timezone());
    }

    /**
     * `?columns=a,b`, and `?columns[]=a&columns[]=b` alike.
     *
     * @return list<string>
     */
    private function requestedColumns(): array
    {
        $columns = request()->input('columns', '');
        $columns = is_array($columns) ? $columns : explode(',', (string) $columns);

        return array_values(array_unique(array_filter(
            $columns,
            static fn (mixed $key): bool => is_string($key) && $key !== '',
        )));
    }
}
