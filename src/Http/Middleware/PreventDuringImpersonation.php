<?php

namespace Lvntr\StarterKit\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Domain\Impersonation\Actions\StopImpersonationAction;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\Impersonation\Queries\CanImpersonateQuery;
use Lvntr\StarterKit\Exceptions\ApiException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The HTTP boundary of an impersonation (security rule 5).
 *
 * Appended to the `web` group by StarterKitServiceProvider (alias
 * `sk.impersonation`). Inert unless the session carries the impersonation
 * keys (ImpersonationSession::isActive()), so a normal request pays one
 * session read and nothing else.
 *
 * While impersonating it does two things:
 *
 *   1. IMPERSONATOR GATE — the session runs as the TARGET, so neither
 *      EnsureUserIsActive (checks the target), RevokeUserAccessAction (clears
 *      sessions by the target's user_id) nor AuthenticateSession (stamps the
 *      target's password hash) can reach the operator behind it. Without this
 *      a deleted or deactivated operator keeps acting as the target until
 *      they click `leave`. Every request therefore re-reads the impersonator
 *      (one query, impersonating sessions only); if the row is gone
 *      (soft-deleted counts) or CanImpersonateQuery::isInactive() refuses it,
 *      StopImpersonationAction ends the session — it audits, logs out fully
 *      and throws 401 — and the request is NOT executed.
 *
 *   2. ROUTE DENY LIST — the routes below would let the operator change the
 *      target's credentials or plant a credential that outlives the
 *      impersonation. Matched on the route NAME (Request::routeIs(), `*`
 *      wildcards), because Fortify's routes live in vendor, not in the
 *      consumer's stubs. JSON → 403 ApiException; Inertia / HTML → redirect
 *      back with an `error` flash.
 *
 * Names verified against vendor/laravel/fortify/routes/routes.php and the
 * kit's stubs/routes/web/*-route.php. A consumer that RENAMES one of the
 * kit's own routes must extend this list — a route missing from it is a
 * sensitive action performed as the target. Fortify routes only pass through
 * here while `fortify.middleware` contains `web` (the default).
 */
class PreventDuringImpersonation
{
    /**
     * @var list<string>
     */
    public const BLOCKED_ROUTES = [
        // Fortify: credentials and identity of the target.
        'user-password.update',
        'user-profile-information.update',
        // Every 2FA route: enable/confirm/disable, QR code, secret key,
        // recovery codes (read and regenerate), and the challenge.
        'two-factor.*',
        // Passkeys (registered only while Features::passkeys() is enabled):
        // passkey.store plants a lasting login credential on the target;
        // the rest are blocked for parity. The guest-only login routes are
        // unreachable by a signed-in session anyway.
        'passkey.*',
        // password.confirm (GET page), password.confirmation (status),
        // password.confirm.store (POST). StartImpersonationAction forgets the
        // operator's confirmation; no confirmation may be earned as the
        // target, so every confirm-gated route stays shut.
        'password.confirm*',
        // Kit: ends the target's other sessions (rehashes the password).
        'browser-sessions.destroy',
        // Kit: personal access tokens / OAuth clients — API credentials that
        // keep working after `leave`.
        'api-tokens.store',
        'api-tokens.destroy',
        'api-clients.store',
        'api-clients.update',
        'api-clients.destroy',
        // Passport's own routes (/oauth/*): approving an authorization or a
        // device code as the target issues access + refresh tokens that keep
        // working after `leave`. GET authorize is included: it approves
        // without a prompt when the client skips authorization. The token
        // endpoint itself is sessionless and never reaches this guard.
        'passport.*',
        // No nested impersonation (CanImpersonateQuery refuses it too).
        'impersonation.start',
        // Kit: the queued export runs, notifies and stays downloadable after
        // `leave`, as the target. Downloading is not blocked.
        'datatable-exports.start',
        // Kit: a view shared as the target stays visible to the team after
        // `leave`. The target's private views are not blocked; replacing or
        // deleting a shared one is refused in DatatableViewController.
        'datatable-views.share',
        // Kit: a linked provider account is a login credential that outlives
        // `leave`. `social-login.accounts` only reads and stays open.
        'social-login.redirect',
        'social-login.callback',
        'social-login.link',
        'social-login.unlink',
        // Kit: an endpoint keeps receiving data after `leave`, and its signing
        // secret is a credential. Reading the tables is not blocked.
        'settings.webhooks.add',
        'settings.webhooks.save',
        'settings.webhooks.remove',
        'settings.webhooks.secret',
        'settings.webhooks.test',
        'settings.webhooks.deliveries.retry',
        // Kit: a retried job runs again after `leave`, and a deleted one is gone
        // for good. Reading the table is not blocked.
        'settings.failed-jobs.retry-all',
        'settings.failed-jobs.flush',
        'settings.failed-jobs.retry',
        'settings.failed-jobs.remove',
        // Kit: an archive holds the database and the app's keys, and a deleted
        // one is gone for good. Reading the list is not blocked.
        'settings.backups.start',
        'settings.backups.download',
        'settings.backups.remove',
        // Kit: opening or closing the site reaches every user and outlives
        // `leave`. Reading the state is not blocked.
        'settings.maintenance.enable',
        'settings.maintenance.disable',
        'sk-developer.clear-cache',
        'roles.syncPermissions',
    ];

    /**
     * User-management writes blocked only when `{user}` is the impersonated
     * account itself: a target holding `users.update` could otherwise change
     * their own password/email there (UserPolicy allows self-updates and the
     * request needs no current password). Edits of OTHER users stay allowed.
     *
     * @var list<string>
     */
    public const SELF_BLOCKED_ROUTES = [
        'users.update',
        'users.destroy',
    ];

    public const MESSAGE_KEY = 'sk-impersonation.blocked';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! ImpersonationSession::isActive()) {
            return $next($request);
        }

        if ($this->impersonatorRevoked()) {
            return $this->endImpersonation($request);
        }

        // Rows are written with the target as causer; the provider stamps this
        // onto each of them. Context travels into queued listeners as well.
        Context::add(ImpersonationSession::IMPERSONATOR_ID, ImpersonationSession::impersonatorId());

        if (! $request->routeIs(...self::BLOCKED_ROUTES) && ! $this->targetsImpersonatedAccount($request)) {
            return $next($request);
        }

        $message = (string) __(self::MESSAGE_KEY);

        if ($this->expectsJson($request)) {
            throw ApiException::forbidden($message);
        }

        // 303: several blocked routes are PUT/DELETE, and a 302 would make
        // the browser repeat that method against the previous page.
        return back(303)->with('error', $message);
    }

    /**
     * Whether the operator behind a signed-in impersonating session has lost
     * the right to it. A guest session with stale keys is left alone: it
     * fails closed (sensitive routes stay blocked) and `leave` logs it out.
     */
    private function impersonatorRevoked(): bool
    {
        $target = Auth::guard(ImpersonationSession::GUARD)->user();

        if ($target === null) {
            return false;
        }

        $impersonatorId = ImpersonationSession::impersonatorId();
        $impersonator = $impersonatorId === null ? null : User::query()->find($impersonatorId);

        return ! $impersonator instanceof User
            || CanImpersonateQuery::isInactive($impersonator)
            || ! CanImpersonateQuery::holdsAllowedRole($impersonator)
            || ! ImpersonationSession::impersonatorMatches($impersonator)
            || ! $target instanceof User
            || ! app(CanImpersonateQuery::class)->targetStillAllowed($impersonator, $target);
    }

    /**
     * StopImpersonationAction re-derives the decision itself; whatever it
     * does (full logout + 401, or — on a race — a restore), the current
     * request must not run, so both outcomes send the client to login. A
     * restored operator is bounced from there to their dashboard by `guest`.
     */
    private function endImpersonation(Request $request): Response
    {
        try {
            app(StopImpersonationAction::class)->execute();
        } catch (ApiException $e) {
            if ($e->getStatusCode() !== 401 || $this->expectsJson($request)) {
                throw $e;
            }

            return redirect()->to($this->loginUrl());
        }

        if ($this->expectsJson($request)) {
            throw ApiException::unauthorized();
        }

        return redirect()->to($this->loginUrl());
    }

    private function targetsImpersonatedAccount(Request $request): bool
    {
        if (! $request->routeIs(...self::SELF_BLOCKED_ROUTES)) {
            return false;
        }

        $param = $request->route('user');
        $id = $param instanceof Model ? $param->getKey() : $param;

        return is_scalar($id) && (string) $id === (string) ImpersonationSession::impersonatedId();
    }

    /**
     * Mirrors ApiExceptionHandler / EnsureUserIsActive: Inertia requests send
     * `Accept: text/html` and are NOT JSON by this test.
     */
    private function expectsJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    private function loginUrl(): string
    {
        return Route::has('login') ? route('login') : url('/login');
    }
}
