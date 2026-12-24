<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\Maintenance\Actions\DisableMaintenanceAction;
use Lvntr\StarterKit\Domain\Maintenance\Actions\EnableMaintenanceAction;
use Lvntr\StarterKit\Domain\Maintenance\MaintenanceState;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

/**
 * Settings > Maintenance Mode. For system_admin only. The route carries the
 * role; every method checks it again.
 */
class MaintenanceController extends Controller
{
    public function show(Request $request): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return $this->respond(MaintenanceState::current());
    }

    public function enable(Request $request, EnableMaintenanceAction $action): JsonResponse
    {
        $this->authorizeSystemAdmin($request);

        $state = $action->execute();

        // Without this cookie the next request of this administrator gets a 503.
        return $this->respond($state, __('sk-maintenance.messages.enabled'))
            ->toResponse($request)
            ->withCookie(MaintenanceModeBypassCookie::create((string) $state->secret));
    }

    public function disable(Request $request, DisableMaintenanceAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        $action->execute();

        return $this->respond(MaintenanceState::current(), __('sk-maintenance.messages.disabled'));
    }

    /** Not to be stored: the link lets anyone past the maintenance page. */
    private function respond(MaintenanceState $state, string $message = 'Operation successful.'): ApiResponse
    {
        return ApiResponse::success($state->toArray(), $message)->header('Cache-Control', 'no-store');
    }

    private function authorizeSystemAdmin(Request $request): void
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->hasRole('system_admin')) {
            throw ApiException::forbidden();
        }
    }
}
