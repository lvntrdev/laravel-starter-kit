<?php

namespace Lvntr\StarterKit\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Lvntr\StarterKit\Domain\Impersonation\Actions\StartImpersonationAction;
use Lvntr\StarterKit\Domain\Impersonation\Actions\StopImpersonationAction;
use Lvntr\StarterKit\Domain\Impersonation\Queries\CanImpersonateQuery;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Start / leave an impersonation (src/routes/impersonation.php).
 *
 * This controller is intentionally thin:
 *   - Authorization + session switch → StartImpersonationAction /
 *     StopImpersonationAction (CanImpersonateQuery is the only rule source)
 *
 * RESPONSES — JSON clients (same test as ApiExceptionHandler) get the API
 * envelope: denials propagate as ApiException, a successful switch returns
 * `{ redirect }`. Inertia / HTML clients get a FULL page visit on success
 * (Inertia::location), never an SPA redirect: the identity, the session id
 * and the CSRF token all rotated, so client state and the csrf meta tag of
 * the previous identity must not survive. A denial redirects back with an
 * `error` flash carrying the translated reason. A disabled feature is a 404
 * for every client (rule 1).
 */
class ImpersonationController extends Controller
{
    /**
     * Become `$user` (the target's route key).
     */
    public function start(Request $request, string $user, StartImpersonationAction $action): Response|ApiResponse
    {
        // Rule 1 before any lookup: indistinguishable from a missing route,
        // and no query is spent on a disabled feature.
        if (! CanImpersonateQuery::enabled()) {
            throw ApiException::notFound();
        }

        $actor = $request->user();

        if (! $actor instanceof User) {
            throw ApiException::forbidden();
        }

        $target = User::query()->find($user);

        if (! $target instanceof User) {
            throw ApiException::notFound();
        }

        try {
            $action->execute($actor, $target);
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 404 || $this->expectsJson($request)) {
                throw $e;
            }

            return back(303)->with('error', $e->getMessage());
        }

        return $this->switchedTo($request, $this->homeUrl());
    }

    /**
     * Return to the impersonator's own account.
     *
     * Deliberately NOT gated on the feature flag: switching the feature off
     * mid-session must not strand an operator inside the target's account.
     */
    public function leave(Request $request, StopImpersonationAction $action): Response|ApiResponse
    {
        try {
            $action->execute();
        } catch (ApiException $e) {
            if ($this->expectsJson($request)) {
                throw $e;
            }

            // 401: the action already logged the session out (the
            // impersonator is gone, inactive, or the session user changed).
            if ($e->getStatusCode() === 401) {
                return redirect()->to($this->loginUrl());
            }

            // 403: the session is not impersonating (e.g. a stale second
            // tab). The wanted end state already holds; reload quietly.
            return back(303);
        }

        return $this->switchedTo($request, $this->leaveUrl());
    }

    private function switchedTo(Request $request, string $url): Response|ApiResponse
    {
        if ($this->expectsJson($request)) {
            return ApiResponse::success(['redirect' => $url]);
        }

        return Inertia::location($url);
    }

    /**
     * Mirrors ApiExceptionHandler / EnsureUserIsActive: Inertia requests send
     * `Accept: text/html` and are NOT JSON by this test.
     */
    private function expectsJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    // The named routes below are consumer-owned (stubs), so each falls back
    // to the kit's conventional path when an app renamed or removed it.

    private function homeUrl(): string
    {
        return Route::has('dashboard.index') ? route('dashboard.index') : url('/dashboard');
    }

    private function leaveUrl(): string
    {
        return Route::has('users.index') ? route('users.index') : $this->homeUrl();
    }

    private function loginUrl(): string
    {
        return Route::has('login') ? route('login') : url('/login');
    }
}
