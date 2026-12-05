<?php

namespace Lvntr\StarterKit\Domain\Impersonation\Actions;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\Impersonation\Queries\CanImpersonateQuery;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: switch the current web session from `$actor` to `$target`.
 *
 * AUTHORIZATION — CanImpersonateQuery, nothing else. A disabled feature is a
 * 404 (indistinguishable from a missing route); every other denial is a 403
 * carrying the translated reason.
 *
 * SEQUENCE (order matters):
 *
 *   1. Audit `impersonation.start` FIRST, so a failing audit write aborts the
 *      switch instead of leaving an unaudited impersonation. The causer is
 *      set explicitly: the activity logger's default causer is "whoever is
 *      authenticated", which would be the target once the switch is done.
 *   2. Write the ImpersonationSession keys (impersonator, impersonated,
 *      started_at) BEFORE the guard switch — the session id migration keeps
 *      session data.
 *   3. Forget `auth.password_confirmed_at`. It is not bound to a user: left in
 *      place, the actor's recent password confirmation would satisfy every
 *      `password.confirm` route AS THE TARGET.
 *   4. `login($target)` with remember = false. A remember-me cookie for the
 *      target would outlive `leave` and re-authenticate the browser as the
 *      target after the session ends. The actor's own recaller cookie (if
 *      any) is left alone: the session id wins over the recaller, so it is
 *      not consulted while the session lives.
 *   5. `regenerate(true)` — explicit, on top of the one inside login(), so
 *      the pre-switch session id is destroyed and the CSRF token rotated even
 *      under a guard whose login() does not regenerate (session fixation).
 *
 * AUTHENTICATESESSION (appended to `web` by StarterKitServiceProvider::
 * attachSessionAuthenticationMiddleware()) — verified against the framework
 * source: the middleware stores an HMAC of the user's password hash under
 * `password_hash_<default guard>` and logs the session out when it stops
 * matching. The switch does NOT trip it:
 *   - SessionGuard::login() itself writes `password_hash_<guard name>` with
 *     the TARGET's hash, in the same call that switches the user;
 *   - after the response, the middleware re-stamps from `$request->user()`,
 *     which is resolved fresh through the auth manager (not cached on the
 *     request), i.e. the target.
 * So the next request carries the target's hash and stays authenticated, and
 * no key is written by hand here. CAVEAT: the two keys only coincide when the
 * app's DEFAULT guard is `web` (ImpersonationSession::GUARD). With another
 * default guard the middleware validates a different key — that setup is not
 * supported for impersonation.
 *
 * KNOWN SIDE EFFECT — login() fires Illuminate\Auth\Events\Login for the
 * target. The keys are already in the session when it fires, so a listener
 * can tell an impersonation apart with ImpersonationSession::isActive().
 */
class StartImpersonationAction extends BaseAction
{
    public function __construct(private readonly CanImpersonateQuery $canImpersonate) {}

    /**
     * @throws ApiException 404 when the feature is disabled, 403 on any other
     *                      denial
     * @throws LogicException when the web guard is not a session guard
     *                        authenticated as `$actor` — the caller must pass
     *                        the session's own user, never an arbitrary one
     */
    public function execute(User $actor, User $target): void
    {
        $reason = $this->canImpersonate->reason($actor, $target);

        if ($reason === CanImpersonateQuery::DENIED_DISABLED) {
            throw ApiException::notFound();
        }

        if ($reason !== null) {
            throw ApiException::forbidden((string) __($reason));
        }

        $guard = $this->guardAuthenticatedAs($actor);
        $session = $guard->getSession();

        activity('audit')
            ->causedBy($actor)
            ->performedOn($target)
            ->event('impersonation.start')
            ->withProperties([
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ])
            ->log('Impersonation started');

        ImpersonationSession::put($actor, $target->getAuthIdentifier());

        $session->forget('auth.password_confirmed_at');

        $guard->login($target);

        $session->regenerate(true);
    }

    private function guardAuthenticatedAs(User $actor): SessionGuard
    {
        // Larastan types this from the package's own auth config; the
        // consumer's config decides the guard at runtime.
        /** @var Guard $guard */
        $guard = Auth::guard(ImpersonationSession::GUARD);

        if (! $guard instanceof SessionGuard) {
            throw new LogicException('Impersonation requires the `'.ImpersonationSession::GUARD.'` guard to be a session guard.');
        }

        $current = $guard->user();

        if ($current === null || (string) $current->getAuthIdentifier() !== (string) $actor->getAuthIdentifier()) {
            throw new LogicException('Impersonation must be started by the user authenticated on the session.');
        }

        return $guard;
    }
}
