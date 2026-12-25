<?php

namespace Lvntr\StarterKit\Domain\Impersonation\Queries;

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Http\Middleware\EnsureUserIsActive;

/**
 * Query: may `$actor` impersonate `$target`?
 *
 * The single source of the impersonation authorization rules. reason()
 * returns the translation key of the FIRST failed rule, or null when every
 * rule passes; check() is `reason() === null`. Order:
 *
 *   1. feature disabled               → denied.disabled  (callers answer 404)
 *   2. actor is already impersonating → denied.nested
 *      actor holds no configured role → denied.role
 *   3. target is the actor            → denied.self
 *      target holds system_admin      → denied.system_admin
 *      target is inactive             → denied.inactive
 *      target does not rank strictly
 *      below the actor                → denied.rank
 *
 * Rules 1-2 alone (no target) are exposed as actorReason()/canStart() for the
 * "may this user start impersonating at all" UI flag.
 *
 * RANK — the same direction as CanManageRoleQuery: system_admin bypasses; an
 * actor without any role ranks nowhere; otherwise EVERY target role's
 * `sort_order` must be strictly greater than the actor's lowest `sort_order`,
 * so an equal-rank peer is refused. It is evaluated per role here instead of
 * by calling CanManageRoleQuery::check(), because that method is typed to
 * App\Models\Role while `$user->roles` hydrates whatever
 * `permission.models.role` names — Spatie's own Role in an app that never
 * repointed it. A role whose `sort_order` is not numeric fails closed.
 * A target with NO role passes the rank rule vacuously — the same reading as
 * UserPolicy::canManage().
 *
 * INACTIVE — the deny-list and normalisation are EnsureUserIsActive's own
 * (deniedStatuses() / normalizeStatus()), not a copy, so a status that cuts an
 * open session also refuses an impersonation. The list applies even when the
 * middleware's kill switch is off: switching off session cutting is not a
 * request to let operators act as banned accounts. A soft-deleted target is
 * inactive too.
 */
class CanImpersonateQuery
{
    /**
     * Fallbacks for a published config/starter-kit.php that predates the
     * `impersonation` block, or carries a partial one (mergeConfigFrom is
     * shallow). They reproduce the shipped literals exactly.
     */
    public const ENABLED_DEFAULT = false;

    /**
     * @var list<string>
     */
    public const ROLES_DEFAULT = ['system_admin'];

    public const DENIED_DISABLED = 'sk-impersonation.denied.disabled';

    public const DENIED_NESTED = 'sk-impersonation.denied.nested';

    public const DENIED_ROLE = 'sk-impersonation.denied.role';

    public const DENIED_SELF = 'sk-impersonation.denied.self';

    public const DENIED_SYSTEM_ADMIN = 'sk-impersonation.denied.system_admin';

    public const DENIED_INACTIVE = 'sk-impersonation.denied.inactive';

    public const DENIED_RANK = 'sk-impersonation.denied.rank';

    public function check(User $actor, User $target): bool
    {
        return $this->reason($actor, $target) === null;
    }

    /**
     * Translation key of the first failed rule, or null when allowed.
     */
    public function reason(User $actor, User $target): ?string
    {
        $actorReason = $this->actorReason($actor);

        if ($actorReason !== null) {
            return $actorReason;
        }

        if ($actor->is($target)) {
            return self::DENIED_SELF;
        }

        if ($target->hasRole(RoleEnum::SystemAdmin)) {
            return self::DENIED_SYSTEM_ADMIN;
        }

        if (self::isInactive($target)) {
            return self::DENIED_INACTIVE;
        }

        if (! $this->outranks($actor, $target)) {
            return self::DENIED_RANK;
        }

        return null;
    }

    /**
     * Rules 1-2 only: may this user start an impersonation of anyone at all?
     */
    public function canStart(User $actor): bool
    {
        return $this->actorReason($actor) === null;
    }

    /**
     * Rules 1-2 only — the translation key of the failed rule, or null.
     */
    public function actorReason(User $actor): ?string
    {
        if (! self::enabled()) {
            return self::DENIED_DISABLED;
        }

        if (ImpersonationSession::isActive()) {
            return self::DENIED_NESTED;
        }

        if (! self::holdsAllowedRole($actor)) {
            return self::DENIED_ROLE;
        }

        return null;
    }

    /**
     * Public so PreventDuringImpersonation can ask it again during a running
     * impersonation, where actorReason() would stop at "nested".
     */
    public static function holdsAllowedRole(User $actor): bool
    {
        $roles = self::allowedRoles();

        return $roles !== [] && $actor->hasAnyRole($roles);
    }

    /**
     * Rule 1. An absent key resolves to the default; any other value counts
     * only when it is boolean-true, so a typo keeps the feature off.
     */
    public static function enabled(): bool
    {
        $configured = config('starter-kit.impersonation.enabled');

        if ($configured === null) {
            return self::ENABLED_DEFAULT;
        }

        return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Role names allowed to impersonate. An absent key resolves to the
     * default; a non-array value or an empty array allows nobody.
     *
     * @return list<string>
     */
    public static function allowedRoles(): array
    {
        $configured = config('starter-kit.impersonation.roles');

        if ($configured === null) {
            $configured = self::ROLES_DEFAULT;
        }

        if (! is_array($configured)) {
            return [];
        }

        $roles = [];

        foreach ($configured as $role) {
            if (is_string($role) && trim($role) !== '') {
                $roles[] = trim($role);
            }
        }

        return array_values(array_unique($roles));
    }

    /**
     * Whether the account is not in a usable state: soft-deleted, or carrying
     * a status EnsureUserIsActive denies. Public so StopImpersonationAction
     * judges "is the impersonator still active" by the very same rule.
     *
     * Only a REAL loaded `status` attribute is consulted (mirrors
     * EnsureUserIsActive::statusOf()): a model without one is never refused,
     * and reading it blindly would throw under strict models.
     */
    public static function isInactive(User $user): bool
    {
        // App\Models\User is consumer-owned: an app may have dropped SoftDeletes.
        if (in_array(SoftDeletes::class, class_uses_recursive($user), true) && $user->trashed()) {
            return true;
        }

        if (! array_key_exists(EnsureUserIsActive::STATUS_ATTRIBUTE, $user->getAttributes())) {
            return false;
        }

        $status = EnsureUserIsActive::normalizeStatus(
            $user->getAttribute(EnsureUserIsActive::STATUS_ATTRIBUTE)
        );

        return $status !== null && in_array($status, EnsureUserIsActive::deniedStatuses(), true);
    }

    /**
     * Role rules for the target of a RUNNING impersonation. reason() would stop
     * at "nested" there; an inactive target is EnsureUserIsActive's job.
     */
    public function targetStillAllowed(User $actor, User $target): bool
    {
        return ! $target->hasRole(RoleEnum::SystemAdmin) && $this->outranks($actor, $target);
    }

    private function outranks(User $actor, User $target): bool
    {
        if ($actor->hasRole(RoleEnum::SystemAdmin)) {
            return true;
        }

        $actorMinSortOrder = $actor->roles->min('sort_order');

        // Same guard as CanManageRoleQuery: casting null → 0 would let a
        // role-less actor outrank everyone.
        if ($actorMinSortOrder === null) {
            return false;
        }

        foreach ($target->roles as $role) {
            $sortOrder = $role->getAttribute('sort_order');

            if (! is_numeric($sortOrder) || (int) $sortOrder <= (int) $actorMinSortOrder) {
                return false;
            }
        }

        // Rank is not privilege: refuse a target who can do something the actor cannot.
        return $target->getAllPermissions()->pluck('name')
            ->diff($actor->getAllPermissions()->pluck('name'))
            ->isEmpty();
    }
}
