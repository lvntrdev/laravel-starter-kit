<?php

namespace Lvntr\StarterKit\Domain\DatatableImport;

use ArrayObject;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Normalizer;

/**
 * Base class for importing the rows of a CSV file into a table.
 *
 * A subclass names the columns, the rules of ONE row and how one row is stored.
 * preview() reports what an import would do; execute() does it, all or nothing:
 * every row is validated before the first write, and a failure during the
 * writes rolls all of them back.
 *
 * importRow() runs inside that database transaction. A rollback undoes rows, not
 * side effects: a mail, job or event listener started there is already on its
 * way when a later row fails. Queue them with `afterCommit()` (or implement
 * `ShouldQueueAfterCommit` / `ShouldDispatchAfterCommit`), or start them from
 * `DB::afterCommit()`.
 *
 * Neither preview() nor execute() calls authorize(); the caller does.
 *
 * @phpstan-type ImportColumn array{key: string, label: string, required?: bool, distinct?: bool, options?: array<string, string>}
 */
abstract class BaseCsvImportAction extends BaseAction
{
    private const SAMPLE_ROWS = 5;

    private const MAX_PREVIEW_ERRORS = 100;

    /**
     * Columns a file may fill, in template order.
     *
     * - `key`: attribute name in rules() and importRow(); no dots
     * - `label`: translation key or plain text
     * - `required`: the column must be mapped (an empty cell is up to rules())
     * - `distinct`: a value may appear only once in the file, ignoring case
     * - `options`: value => displayed label; a cell may hold either one. It does
     *   not restrict the cell, rules() has to.
     *
     * @return list<ImportColumn>
     */
    abstract public function columns(Authenticatable $user): array;

    /**
     * Validation rules for one row, keyed by column key. Resolved once per file.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(Authenticatable $user): array;

    /**
     * Store one valid row. It holds the mapped columns only; an empty cell is null.
     *
     * @param  array<string, string|null>  $row
     */
    abstract public function importRow(array $row, Authenticatable $user): void;

    /**
     * Extra check on top of the permission the import is registered with.
     */
    public function authorize(Authenticatable $user): bool
    {
        return true;
    }

    public function maxRows(): int
    {
        return (int) (config('starter-kit.datatable.import_max_rows') ?? 1000);
    }

    /**
     * What an import of this file would do. Writes nothing.
     *
     * Rows are not validated while a required column is unmapped. Maps are
     * ArrayObject so that an empty one is `{}` in JSON, not `[]`.
     *
     * @param  array<array-key, mixed>|null  $mapping  column key => header index; null matches the headers by name
     * @return array{headers: list<string>, mapping: ArrayObject<string, int>, missing: list<string>, rows: int, sample: list<ArrayObject<string, string|null>>, errors: ArrayObject<string, list<string>>, error_count: int}
     *
     * @throws ValidationException on `file` or `mapping`
     */
    public function preview(string $path, ?array $mapping, Authenticatable $user): array
    {
        $file = (new CsvImportReader)->read($path, $this->maxRows());
        $columns = $this->columns($user);
        $mapping = $mapping === null
            ? $this->guessMapping($columns, $file['headers'])
            : $this->normaliseMapping($mapping, $columns, count($file['headers']));

        $missing = $this->missingLabels($columns, $mapping);
        $rows = $this->mapRows($file['rows'], $columns, $mapping);
        $errors = $missing === [] ? $this->rowErrors($rows, $file['overlong'], $columns, $user) : [];

        return [
            'headers' => $file['headers'],
            'mapping' => new ArrayObject($mapping),
            'missing' => $missing,
            'rows' => count($rows),
            'sample' => array_map(
                fn (array $row): ArrayObject => new ArrayObject($row),
                array_slice($rows, 0, self::SAMPLE_ROWS),
            ),
            'errors' => new ArrayObject(array_slice($errors, 0, self::MAX_PREVIEW_ERRORS)),
            'error_count' => count($errors),
        ];
    }

    /**
     * Import every row of the file, or none.
     *
     * @param  array<array-key, mixed>  $mapping  column key => header index
     * @return int number of rows written
     *
     * @throws ValidationException on `file`, `mapping`, `rows.{row}.{column}` or `rows.{row}`
     */
    public function execute(string $path, array $mapping, Authenticatable $user): int
    {
        $file = (new CsvImportReader)->read($path, $this->maxRows());
        $columns = $this->columns($user);
        $mapping = $this->normaliseMapping($mapping, $columns, count($file['headers']));
        $missing = $this->missingLabels($columns, $mapping);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'mapping' => __('sk-datatable.import_missing_columns', ['columns' => implode(', ', $missing)]),
            ]);
        }

        // Without a single mapped column every row would be stored empty.
        if ($mapping === []) {
            $this->failMapping();
        }

        $rows = $this->mapRows($file['rows'], $columns, $mapping);
        $errors = $this->rowErrors($rows, $file['overlong'], $columns, $user);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($rows, $user): void {
            foreach ($rows as $number => $row) {
                // Converted here, not around the transaction: after the commit
                // the same exception would wrongly report that nothing was written.
                try {
                    $this->importRow($row, $user);
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages([
                        "rows.{$number}" => __('sk-datatable.import_already_exists'),
                    ]);
                }
            }
        });

        return count($rows);
    }

    /**
     * Match headers to columns by translated label, then by key. Labels go first
     * for all columns: they are what the template file carries.
     *
     * @param  list<ImportColumn>  $columns
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    private function guessMapping(array $columns, array $headers): array
    {
        $free = array_filter(array_map($this->matchKey(...), $headers), fn (string $header): bool => $header !== '');
        $found = [];

        foreach ([$this->labels($columns), array_column($columns, 'key', 'key')] as $names) {
            foreach ($names as $key => $name) {
                $index = isset($found[$key]) ? false : array_search($this->matchKey($name), $free, true);

                if ($index !== false) {
                    $found[$key] = $index;
                    unset($free[$index]);
                }
            }
        }

        // Column order, whichever pass found them.
        return array_filter(
            array_map(fn (string $key): ?int => $found[$key] ?? null, array_column($columns, 'key', 'key')),
            fn (?int $index): bool => $index !== null,
        );
    }

    /**
     * The only place a client-supplied mapping is checked. Multipart sends
     * strings: "0" is an index, null and "" mean "not mapped".
     *
     * @param  array<array-key, mixed>  $mapping
     * @param  list<ImportColumn>  $columns
     * @return array<string, int>
     *
     * @throws ValidationException on `mapping`
     */
    private function normaliseMapping(array $mapping, array $columns, int $headerCount): array
    {
        $keys = array_column($columns, 'key');
        $result = [];

        foreach ($mapping as $key => $index) {
            if (! in_array((string) $key, $keys, true)) {
                $this->failMapping();
            }

            if ($index === null || $index === '') {
                continue;
            }

            if (is_string($index) && ctype_digit($index)) {
                $index = (int) $index;
            }

            if (! is_int($index) || $index < 0 || $index >= $headerCount || in_array($index, $result, true)) {
                $this->failMapping();
            }

            $result[$key] = $index;
        }

        return $result;
    }

    /**
     * @param  list<ImportColumn>  $columns
     * @param  array<string, int>  $mapping
     * @return list<string>
     */
    private function missingLabels(array $columns, array $mapping): array
    {
        $required = array_filter($columns, fn (array $column): bool => $column['required'] ?? false);

        return array_values(array_diff_key($this->labels($required), $mapping));
    }

    /**
     * @param  array<int, list<string>>  $rows
     * @param  list<ImportColumn>  $columns
     * @param  array<string, int>  $mapping
     * @return array<int, array<string, string|null>>
     */
    private function mapRows(array $rows, array $columns, array $mapping): array
    {
        $options = array_column($columns, 'options', 'key');
        $lowered = array_map(fn (array $labels): array => array_map($this->lower(...), $labels), $options);

        return array_map(function (array $cells) use ($mapping, $options, $lowered): array {
            $row = [];

            foreach ($mapping as $key => $index) {
                $cell = $this->cell($cells[$index] ?? '');

                $row[$key] = $cell !== null && isset($options[$key])
                    ? $this->optionValue($cell, $options[$key], $lowered[$key])
                    : $cell;
            }

            return $row;
        }, $rows);
    }

    private function cell(string $cell): ?string
    {
        $cell = Str::trim($cell);

        // Undo the formula guard of DatatableQueryBuilder::exportCell().
        if (preg_match("/^'[=+\-@]/", $cell) === 1) {
            $cell = substr($cell, 1);
        }

        return $cell === '' ? null : $cell;
    }

    /**
     * Value of the option whose label the cell holds, else the cell itself. An
     * exact value wins over a label: another option may be labelled like it. A
     * label shared by several options is left as is, so that rules() refuse it
     * instead of one of them being picked by chance.
     *
     * @param  array<array-key, string>  $labels
     * @param  array<array-key, string>  $lowered
     */
    private function optionValue(string $cell, array $labels, array $lowered): string
    {
        if (array_key_exists($cell, $labels)) {
            return $cell;
        }

        $matches = array_keys($labels, $cell, true);

        if ($matches === []) {
            $matches = array_keys($lowered, $this->lower($cell), true);
        }

        return count($matches) === 1 ? (string) $matches[0] : $cell;
    }

    /**
     * @param  array<int, array<string, string|null>>  $rows
     * @param  array<int, true>  $overlong  by row number
     * @param  list<ImportColumn>  $columns
     * @return array<string, list<string>>
     */
    private function rowErrors(array $rows, array $overlong, array $columns, Authenticatable $user): array
    {
        $rules = $this->rules($user);
        $labels = $this->labels($columns);
        $distinct = array_column(array_filter($columns, fn (array $column): bool => $column['distinct'] ?? false), 'key');
        $seen = [];
        $errors = [];

        foreach ($rows as $number => $row) {
            // Its cells may sit under the wrong headers: no use in checking them.
            if (isset($overlong[$number])) {
                $errors["rows.{$number}"] = [__('sk-datatable.import_too_many_cells')];

                continue;
            }

            $messages = Validator::make($row, $rules, [], $labels)->errors()->messages();

            foreach ($distinct as $key) {
                if (! isset($row[$key])) {
                    continue;
                }

                $value = mb_strtolower($row[$key]);

                if (isset($seen[$key][$value])) {
                    $messages[$key][] = __('sk-datatable.import_duplicate_in_file', ['row' => $seen[$key][$value]]);
                } else {
                    $seen[$key][$value] = $number;
                }
            }

            foreach ($messages as $key => $list) {
                $errors["rows.{$number}.{$key}"] = $list;
            }
        }

        return $errors;
    }

    /**
     * @param  array<int, ImportColumn>  $columns
     * @return array<string, string> translated label by column key
     */
    private function labels(array $columns): array
    {
        return array_map(function (string $label): string {
            // is_string(): a plain text such as `auth` resolves to a translation group (array).
            $translated = __($label);

            return is_string($translated) ? $translated : $label;
        }, array_column($columns, 'label', 'key'));
    }

    /**
     * Lower case, with the Turkish `İ` and `ı` both read as `i`.
     */
    private function lower(string $value): string
    {
        // mb_strtolower('İ') is `i` followed by a combining dot.
        return str_replace(["i\u{0307}", 'ı'], 'i', mb_strtolower($value));
    }

    /**
     * Header name without case, accents, spaces and punctuation. Letters are kept
     * in any script: reduced to ASCII, two Cyrillic or CJK names could look alike.
     */
    private function matchKey(string $name): string
    {
        $name = (string) Normalizer::normalize($this->lower($name), Normalizer::FORM_KD);

        return (string) preg_replace('/[\x{0300}-\x{036F}]|[^\p{L}\p{M}\p{N}]/u', '', $name);
    }

    /**
     * @throws ValidationException
     */
    private function failMapping(): never
    {
        throw ValidationException::withMessages(['mapping' => __('sk-datatable.import_invalid_mapping')]);
    }
}
