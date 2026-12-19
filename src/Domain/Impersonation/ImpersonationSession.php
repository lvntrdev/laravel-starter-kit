<?php

namespace Lvntr\StarterKit\Domain\Impersonation;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;

/**
 * The impersonation state, as it lives in the web session.
 *
 * Pure session reads and writes — no query, no guard resolution — so it is
 * safe to call from middleware, a shared Inertia prop or an auth event
 * listener on every request.
 *
 * Three keys:
 *
 *   IMPERSONATOR_ID  who started the impersonation (the account `leave`
 *                    restores). Its presence alone is what isActive() reports,
 *                    so a partial key set still counts as "impersonating" and
 *                    keeps the sensitive routes blocked (fail closed).
 *   IMPERSONATED_ID  who is being impersonated. StopImpersonationAction
 *                    restores the impersonator ONLY while the session's
 *                    authenticated user is still this account: if the session
 *                    user ever changes behind the keys' back (target deleted
 *                    mid-impersonation → guest → a later login on the same
 *                    browser keeps the session data), `leave` must not become
 *                    a password-free login as the impersonator.
 *   STARTED_AT       unix timestamp of the start (informational; there is no
 *                    automatic expiry).
 *
 * Values are scalars only, so the store stays valid under the `json` session
 * serializer.
 */
class ImpersonationSession
{
    /**
     * The session guard impersonation runs on. Fortify, AuthenticateSession
     * and the panel all authenticate through it.
     */
    public const GUARD = 'web';

    public const IMPERSONATOR_ID = 'impersonator_id';

    public const IMPERSONATED_ID = 'impersonated_id';

    public const STARTED_AT = 'impersonation_started_at';

    /** sha256 of the operator's password hash at start — never the hash itself. */
    public const IMPERSONATOR_FINGERPRINT = 'impersonator_fingerprint';

    /**
     * @var list<string>
     */
    public const KEYS = [
        self::IMPERSONATOR_ID,
        self::IMPERSONATED_ID,
        self::STARTED_AT,
        self::IMPERSONATOR_FINGERPRINT,
    ];

    public static function isActive(): bool
    {
        return self::impersonatorId() !== null;
    }

    /**
     * Whether a stored `sessions.payload` is an impersonating session. Reads
     * the top-level key only: the same name inside flashed input or a string
     * proves nothing. An unreadable (encrypted) payload is not recognised.
     */
    public static function isActiveInPayload(string $payload): bool
    {
        $raw = (string) base64_decode($payload, true);

        $data = config('session.serialization', 'php') === 'json'
            ? json_decode($raw, true)
            : @unserialize($raw, ['allowed_classes' => false]);

        $id = is_array($data) ? ($data[self::IMPERSONATOR_ID] ?? null) : null;

        return is_int($id) || (is_string($id) && $id !== '');
    }

    public static function impersonatorId(): int|string|null
    {
        return self::identifier(self::IMPERSONATOR_ID);
    }

    public static function impersonatedId(): int|string|null
    {
        return self::identifier(self::IMPERSONATED_ID);
    }

    public static function startedAt(): ?Carbon
    {
        $value = session()->get(self::STARTED_AT);

        if (! is_int($value)) {
            return null;
        }

        return Carbon::createFromTimestamp($value, date_default_timezone_get());
    }

    /**
     * Write the state. Called by StartImpersonationAction BEFORE the guard
     * switch: SessionGuard::login() migrates the session id but keeps its
     * data, so the keys survive the regeneration.
     */
    public static function put(Authenticatable $impersonator, int|string $impersonatedId): void
    {
        session()->put([
            self::IMPERSONATOR_ID => $impersonator->getAuthIdentifier(),
            self::IMPERSONATED_ID => $impersonatedId,
            self::STARTED_AT => Carbon::now()->getTimestamp(),
            self::IMPERSONATOR_FINGERPRINT => self::fingerprint($impersonator),
        ]);
    }

    /**
     * Whether the operator's password is still the one they had at start. A
     * password reset or "log out other devices" (which rehashes it) from any
     * browser must end the impersonation too: AuthenticateSession only checks
     * the TARGET's hash in this session. Missing fingerprint = fail closed.
     */
    public static function impersonatorMatches(Authenticatable $impersonator): bool
    {
        $stored = session()->get(self::IMPERSONATOR_FINGERPRINT);

        return is_string($stored) && hash_equals($stored, self::fingerprint($impersonator));
    }

    private static function fingerprint(Authenticatable $user): string
    {
        return hash('sha256', (string) $user->getAuthPassword());
    }

    public static function clear(): void
    {
        session()->forget(self::KEYS);
    }

    private static function identifier(string $key): int|string|null
    {
        $value = session()->get($key);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }
}
