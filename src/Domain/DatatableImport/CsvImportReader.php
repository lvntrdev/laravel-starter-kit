<?php

namespace Lvntr\StarterKit\Domain\DatatableImport;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reads an uploaded CSV into a header list and its data rows.
 *
 * Accepts what the kit's own CSV export writes and what a spreadsheet saves:
 * `,` `;` or tab separated, UTF-8 with or without BOM, or the single-byte
 * encoding set in `starter-kit.datatable.import_fallback_encoding`.
 *
 * The content is parsed in memory; nothing is written to disk.
 */
class CsvImportReader
{
    private const DELIMITERS = [',', ';', "\t"];

    private const BOM = "\xEF\xBB\xBF";

    /** A quoted field with the separator before it. As in fgetcsv(), only spaces may precede the quote. */
    private const QUOTED = '(\A|[,;\t]) *+"(?:[^"]++|"")*+"';

    /**
     * Rows are keyed by the row number a spreadsheet shows: the header is 1, a
     * cell with line breaks is still one row, and blank rows are left out but
     * counted. `overlong` lists the rows with a value to the right of the last
     * header: such a row is shifted, or its delimiter was not quoted.
     *
     * @return array{headers: list<string>, rows: array<int, list<string>>, overlong: array<int, true>}
     *
     * @throws ValidationException on `file` when it is empty, unreadable or has more than $maxRows data rows
     */
    public function read(string $path, int $maxRows): array
    {
        // Not php://temp: that one spills larger files to disk.
        $stream = fopen('php://memory', 'w+b');

        if ($stream === false) {
            $this->failUnreadable();
        }

        try {
            $content = $this->content($path);
            $delimiter = $this->detectDelimiter($content);

            fwrite($stream, $content);
            rewind($stream);
            $headers = $this->record($stream, $delimiter);

            if ($headers === null || $this->isBlank($headers)) {
                $this->failUnreadable();
            }

            $rows = [];
            $overlong = [];
            $number = 1;

            while (($cells = $this->record($stream, $delimiter)) !== null) {
                $number++;

                if ($this->isBlank($cells)) {
                    continue;
                }

                if (count($rows) >= $maxRows) {
                    throw ValidationException::withMessages([
                        'file' => __('sk-datatable.import_too_many_rows', ['max' => $maxRows]),
                    ]);
                }

                $rows[$number] = $cells;

                if (! $this->isBlank(array_slice($cells, count($headers)))) {
                    $overlong[$number] = true;
                }
            }

            return [
                'headers' => array_map(fn (string $header): string => Str::trim($header), $headers),
                'rows' => $rows,
                'overlong' => $overlong,
            ];
        } finally {
            fclose($stream);
        }
    }

    /**
     * File content as UTF-8 without BOM.
     */
    private function content(string $path): string
    {
        $content = is_file($path) ? @file_get_contents($path) : false;

        // A NUL byte means UTF-16 or a binary file (xlsx, image), not a CSV.
        if ($content === false || str_contains($content, "\0")) {
            $this->failUnreadable();
        }

        if (str_starts_with($content, self::BOM)) {
            $content = substr($content, strlen(self::BOM));
        }

        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        $encoding = (string) (config('starter-kit.datatable.import_fallback_encoding') ?? 'Windows-1254');

        return (string) mb_convert_encoding($content, 'UTF-8', $encoding);
    }

    /**
     * The separator found most often in the header record, outside quoted
     * fields; `,` on a tie.
     *
     * @throws ValidationException
     */
    private function detectDelimiter(string $content): string
    {
        // The pattern also matches nothing at all: anything but 1 is a PCRE error.
        if (preg_match('/\A(?:'.self::QUOTED.'|[^\r\n,;\t]++|[,;\t])*+/', $content, $match) !== 1) {
            $this->failUnreadable();
        }

        $header = (string) preg_replace('/'.self::QUOTED.'/', '$1', $match[0]);

        $best = self::DELIMITERS[0];

        foreach (self::DELIMITERS as $delimiter) {
            if (substr_count($header, $delimiter) > substr_count($header, $best)) {
                $best = $delimiter;
            }
        }

        return $best;
    }

    /**
     * Next record, in the dialect DatatableQueryBuilder::writeExport() writes.
     *
     * @param  resource  $stream
     * @return list<string>|null null at the end of the file
     */
    private function record($stream, string $delimiter): ?array
    {
        $cells = fgetcsv($stream, null, $delimiter, '"', '');

        // A blank line is [null].
        return $cells === false ? null : array_map(fn (?string $cell): string => (string) $cell, $cells);
    }

    /**
     * @param  list<string>  $cells
     */
    private function isBlank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (Str::trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws ValidationException
     */
    private function failUnreadable(): never
    {
        throw ValidationException::withMessages(['file' => __('sk-datatable.import_unreadable_file')]);
    }
}
