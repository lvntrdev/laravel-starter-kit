<?php

namespace Lvntr\StarterKit\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lvntr\StarterKit\Domain\DatatableImport\BaseCsvImportAction;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Facades\DatatableImports;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * CSV import into a registered table: its columns, a template file, a preview
 * and the import itself.
 *
 * Every endpoint authorizes before it reads any other input. The uploaded file
 * is read from PHP's temporary path and never stored; neither its name nor its
 * content is logged.
 */
class DatatableImportController extends Controller
{
    public function columns(Request $request, string $key): ApiResponse|JsonResponse
    {
        $action = $this->authorizedAction($request, $key);

        return to_api([
            'columns' => $this->columnList($action, $request),
            'max_rows' => $action->maxRows(),
        ]);
    }

    /**
     * A CSV with the header line only: an example row would be imported by accident.
     */
    public function template(Request $request, string $key): StreamedResponse
    {
        $action = $this->authorizedAction($request, $key);
        $labels = array_column($this->columnList($action, $request), 'label');

        // The export's delimiter, unless CsvImportReader could not read it back.
        $delimiter = config('starter-kit.datatable.export_delimiter');
        $delimiter = in_array($delimiter, [',', ';', "\t"], true) ? $delimiter : ',';

        return response()->streamDownload(function () use ($labels, $delimiter): void {
            $out = fopen('php://output', 'w');

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $labels, $delimiter, '"', '');

            fclose($out);
        }, "{$key}-template.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function preview(Request $request, string $key): ApiResponse|JsonResponse
    {
        $action = $this->authorizedAction($request, $key);
        $input = $request->validate(['file' => $this->fileRules(), 'mapping' => ['nullable', 'array']]);

        return to_api($action->preview($input['file']->getPathname(), $input['mapping'] ?? null, $request->user()));
    }

    public function run(Request $request, string $key): ApiResponse|JsonResponse
    {
        $action = $this->authorizedAction($request, $key);
        $input = $request->validate(['file' => $this->fileRules(), 'mapping' => ['required', 'array']]);

        $imported = 0;
        $committed = false;

        try {
            // One transaction with the audit entry: no import without a trace.
            DB::transaction(function () use ($action, $input, $request, $key, &$imported, &$committed): void {
                // Callbacks run in the order their transactions finished: in a
                // nested one that ends first, this runs before any listener.
                DB::transaction(function () use (&$committed): void {
                    DB::afterCommit(function () use (&$committed): void {
                        $committed = true;
                    });
                });

                $imported = $action->execute($input['file']->getPathname(), $input['mapping'], $request->user());

                activity('audit')
                    ->causedBy($request->user())
                    ->event('import')
                    ->withProperties(['resource' => $key, 'rows' => $imported])
                    ->log('datatable.import');
            });
        } catch (Throwable $e) {
            if (! $committed) {
                throw $e;
            }

            // The rows are stored and only an after-commit listener failed (e.g.
            // the queue is down): an error here would invite a second import.
            report($e);
        }

        return to_api(['imported' => $imported], __('sk-datatable.import_success', ['count' => $imported]));
    }

    private function authorizedAction(Request $request, string $key): BaseCsvImportAction
    {
        $import = DatatableImports::get($key) ?? throw ApiException::notFound();

        if (Gate::denies($import['permission'])) {
            throw ApiException::forbidden();
        }

        $action = app($import['action']);

        if (! $action->authorize($request->user())) {
            throw ApiException::forbidden();
        }

        return $action;
    }

    /**
     * What a client may know about the columns, with translated labels.
     *
     * @return list<array{key: string, label: string, required: bool}>
     */
    private function columnList(BaseCsvImportAction $action, Request $request): array
    {
        return array_map(function (array $column): array {
            // Same lookup as BaseCsvImportAction::labels(), or the template's
            // headers would not be matched on upload.
            $label = __($column['label']);

            return [
                'key' => $column['key'],
                'label' => is_string($label) ? $label : $column['label'],
                'required' => $column['required'] ?? false,
            ];
        }, $action->columns($request->user()));
    }

    /**
     * @return list<string>
     */
    private function fileRules(): array
    {
        $max = (int) (config('starter-kit.datatable.import_max_kilobytes') ?? 2048);

        return ['required', 'file', 'extensions:csv,txt', "max:{$max}"];
    }
}
