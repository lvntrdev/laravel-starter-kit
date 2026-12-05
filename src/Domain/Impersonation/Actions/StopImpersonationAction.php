<?php

namespace Lvntr\StarterKit\Domain\Impersonation\Actions;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\Impersonation\Queries\CanImpersonateQuery;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Exceptions\ApiException;

/**
 * Action: end the impersonation and give the session back to the impersonator.
 *
 * Restoring is a password-free login, so it happens ONLY when all of these
 * hold; otherwise the session is logged out completely:
 *
 *   - the session's authenticated user is still the impersonated account
 *     (ImpersonationSession::IMPERSONATED_ID). If the session user changed
 *     behind the keys' back, the stored impersonator id is not trusted;
 *   - the impersonator still exists (soft-deleted counts as gone);
 *   - the impersonator is not inactive (CanImpersonateQuery::isInactive(),
 *     i.e. EnsureUserIsActive's deny-list).
 *
 * RESTORE SEQUENCE: audit `impersonation.stop` → forget
 * `auth.password_confirmed_at` → `login($impersonator)` (remember = false; the
 * impersonator's own recaller cookie, if any, was never touched) → clear the
 * keys → `regenerate(true)`. login() re-stamps AuthenticateSession's password
 * hash for the impersonator — see StartImpersonationAction for the full
 * finding; the next request stays authenticated.
 *
 * FULL LOGOUT: audit → logoutCurrentDevice() → invalidate() (drops the keys
 * with everything else) → regenerateToken() → throw ApiException 401.
 * logoutCurrentDevice(), NOT logout(): logout() cycles the current user's
 * remember token, and the current user is the TARGET — that would sign the
 * real person out of their own remembered devices. The 401 is how the
 * `: User` contract signals "nobody was restored"; the caller should send the
 * browser to the login page. The session changes are already made when it is
 * thrown.
 *
 * AUDIT: causer = the impersonator (soft-deleted included); if that row no
 * longer exists at all the entry is logged anonymously — never with the
 * logger's default causer, which would be the target. Subject = the
 * impersonated account. Properties: ip, user_agent.
 */
class StopImpersonationAction extends BaseAction
{
    /**
     * @return User the restored impersonator, now authenticated on the session
     *
     * @throws ApiException 403 when the session is not impersonating, 401 after
     *                      a full logout
     * @throws LogicException when the web guard is not a session guard
     */
    public function execute(): User
    {
        if (! ImpersonationSession::isActive()) {
            throw ApiException::forbidden();
        }

        $guard = $this->sessionGuard();
        $session = $guard->getSession();

        $impersonatorId = ImpersonationSession::impersonatorId();
        $impersonatedId = ImpersonationSession::impersonatedId();
        $current = $guard->user();

        $bound = $current instanceof User
            && $impersonatedId !== null
            && (string) $current->getAuthIdentifier() === (string) $impersonatedId;

        $impersonator = $impersonatorId === null ? null : User::query()->find($impersonatorId);

        $restorable = $bound
            && $impersonator instanceof User
            && ! CanImpersonateQuery::isInactive($impersonator)
            && ImpersonationSession::impersonatorMatches($impersonator);

        $this->audit(
            $impersonator ?? $this->findIncludingTrashed($impersonatorId),
            $bound ? $current : $this->findIncludingTrashed($impersonatedId),
        );

        if (! $restorable) {
            $guard->logoutCurrentDevice();
            $session->invalidate();
            $session->regenerateToken();

            throw ApiException::unauthorized();
        }

        $session->forget('auth.password_confirmed_at');

        $guard->login($impersonator);

        ImpersonationSession::clear();

        $session->regenerate(true);

        return $impersonator;
    }

    private function audit(?User $impersonator, ?User $impersonated): void
    {
        $logger = activity('audit');

        if ($impersonator instanceof User) {
            $logger->causedBy($impersonator);
        } else {
            $logger->causedByAnonymous();
        }

        if ($impersonated instanceof User) {
            $logger->performedOn($impersonated);
        }

        $logger
            ->event('impersonation.stop')
            ->withProperties([
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ])
            ->log('Impersonation stopped');
    }

    /**
     * Audit attribution only — never used to authenticate. Removing the
     * soft-delete scope is a no-op on a model that does not use it.
     */
    private function findIncludingTrashed(int|string|null $id): ?User
    {
        if ($id === null) {
            return null;
        }

        return User::query()->withoutGlobalScope(SoftDeletingScope::class)->find($id);
    }

    private function sessionGuard(): SessionGuard
    {
        // Larastan types this from the package's own auth config; the
        // consumer's config decides the guard at runtime.
        /** @var Guard $guard */
        $guard = Auth::guard(ImpersonationSession::GUARD);

        if (! $guard instanceof SessionGuard) {
            throw new LogicException('Impersonation requires the `'.ImpersonationSession::GUARD.'` guard to be a session guard.');
        }

        return $guard;
    }
}
