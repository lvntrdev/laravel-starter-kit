<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\FailedJob\Actions\DeleteFailedJobAction;
use Lvntr\StarterKit\Domain\FailedJob\Actions\FlushFailedJobsAction;
use Lvntr\StarterKit\Domain\FailedJob\Actions\RetryAllFailedJobsAction;
use Lvntr\StarterKit\Domain\FailedJob\Actions\RetryFailedJobAction;
use Lvntr\StarterKit\Domain\FailedJob\FailedJobs;
use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Domain\FailedJob\Queries\FailedJobDatatableQuery;
use Lvntr\StarterKit\Domain\FailedJob\Queries\FailedJobSummaryQuery;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Requests\Admin\FailedJob\FailedJobsUpToRequest;
use Lvntr\StarterKit\Http\Resources\Admin\FailedJob\FailedJobDetailResource;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

/**
 * Settings > Failed jobs. For system_admin only. The route carries the role;
 * every method and the FormRequest check it again.
 *
 * `$job` is a plain id, not a bound model: binding runs before the role check
 * and would query a table that may not exist.
 */
class FailedJobController extends Controller
{
    public function summary(Request $request, FailedJobSummaryQuery $query): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return to_api($query->get());
    }

    public function jobs(Request $request, FailedJobDatatableQuery $query): ApiResponse
    {
        $this->authorizeSystemAdmin($request);
        $this->ensureAvailable();

        return $query->response();
    }

    public function detail(Request $request, int $job): ApiResponse
    {
        $this->authorizeSystemAdmin($request);
        $this->ensureAvailable();

        $row = FailedJob::query()->find($job) ?? throw ApiException::notFound(__('sk-failed-jobs.errors.not_found'));

        return to_api(new FailedJobDetailResource($row));
    }

    public function retry(Request $request, int $job, RetryFailedJobAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);
        $this->ensureAvailable();

        $action->execute($job);

        return to_api(message: __('sk-failed-jobs.messages.retried'));
    }

    public function remove(Request $request, int $job, DeleteFailedJobAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);
        $this->ensureAvailable();

        $action->execute($job);

        return to_api(message: __('sk-message.deleted', ['entity' => __('sk-failed-jobs.entity')]));
    }

    public function retryAll(FailedJobsUpToRequest $request, RetryAllFailedJobsAction $action): ApiResponse
    {
        $this->ensureAvailable();

        $result = $action->execute($request->integer('up_to'));

        return to_api($result, __('sk-failed-jobs.messages.retried_all', ['count' => $result['retried']]));
    }

    public function flush(FailedJobsUpToRequest $request, FlushFailedJobsAction $action): ApiResponse
    {
        $this->ensureAvailable();

        $deleted = $action->execute($request->integer('up_to'));

        return to_api(['deleted' => $deleted], __('sk-failed-jobs.messages.flushed', ['count' => $deleted]));
    }

    private function authorizeSystemAdmin(Request $request): void
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->hasRole('system_admin')) {
            throw ApiException::forbidden();
        }
    }

    private function ensureAvailable(): void
    {
        if (($reason = FailedJobs::unavailableReason()) !== null) {
            throw ApiException::unprocessable($reason);
        }
    }
}
