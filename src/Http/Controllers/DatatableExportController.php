<?php

namespace Lvntr\StarterKit\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportStore;
use Lvntr\StarterKit\Domain\DatatableExport\ExportDatatableJob;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Facades\DatatableExports;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Queued CSV exports: start one, download the finished file.
 *
 * Both endpoints authorize against the permission the export was registered
 * with. The file is looked up in the signed-in user's own folder, so another
 * user's export is a 404, the same as an unknown or expired one.
 */
class DatatableExportController extends Controller
{
    public function store(Request $request, string $key): ApiResponse|JsonResponse
    {
        $source = $this->authorizedSource($key);
        $user = $request->user();

        $source($user)->assertQueueable();

        ExportDatatableJob::dispatch(
            $key,
            $user->getAuthIdentifier(),
            (string) Str::uuid(),
            app()->getLocale(),
            // input() is what assertQueueable() just read (query and body), so the
            // job runs what was checked. An absent key stays absent: `columns` set
            // to null would mean "no columns".
            Arr::only($request->input(), ['filter', 'sort', 'columns']),
        );

        return to_api(null, __('sk-datatable.export_queued'), 202);
    }

    public function download(Request $request, DatatableExportStore $store, string $key, string $id): StreamedResponse
    {
        $this->authorizedSource($key);

        $path = $store->find($request->user(), $key, $id) ?? throw ApiException::notFound();

        return $store->disk()->download($path, headers: [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function authorizedSource(string $key): Closure
    {
        $export = DatatableExports::get($key) ?? throw ApiException::notFound();

        if (Gate::denies($export['permission'])) {
            throw ApiException::forbidden();
        }

        return $export['source'];
    }
}
