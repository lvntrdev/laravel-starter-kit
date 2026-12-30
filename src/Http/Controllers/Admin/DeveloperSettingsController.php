<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Throwable;

class DeveloperSettingsController extends Controller
{
    public function links(Request $request): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        // viewApiDocs is only registered while serving the api-dock routes.
        return ApiResponse::success([
            'docs' => Route::has('api-dock.docs') && Gate::allows('api-docs.read') ? route('api-dock.docs') : null,
            'components' => Route::has('sk-components.show') ? route('sk-components.show') : null,
            'horizon' => Route::has('horizon.index') ? route('horizon.index') : null,
            'telescope' => Route::has('telescope') ? route('telescope') : null,
            'pulse' => Route::has('pulse') ? route('pulse') : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function clearCache(Request $request): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        // optimize:clear would also flush application data from the default cache store.
        try {
            foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear'] as $command) {
                if (Artisan::call($command) !== 0) {
                    return ApiResponse::error(__('sk-developer.cache_failed'), 500);
                }
            }
        } catch (Throwable $exception) {
            report($exception);

            return ApiResponse::error(__('sk-developer.cache_failed'), 500);
        }

        return ApiResponse::success();
    }

    private function authorizeSystemAdmin(Request $request): void
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasRole('system_admin')) {
            throw ApiException::forbidden();
        }
    }
}
