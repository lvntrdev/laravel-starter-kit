<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;

/**
 * "The signed-in user asked to link this provider", kept in the session while
 * the browser is at the provider. Without it the callback never links.
 */
final class SocialLinkIntent
{
    public const SESSION_KEY = 'social_login.link_intent';

    public const LIFETIME_MINUTES = 10;

    public static function put(Session $session, string $provider, Authenticatable $user): void
    {
        $session->put(self::SESSION_KEY, [
            'provider' => $provider,
            'user_id' => (string) $user->getAuthIdentifier(),
            'password' => self::passwordVersion($user),
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
        ]);
    }

    /** The stored intent, removed from the session; null when there is none. */
    public static function pull(Session $session): mixed
    {
        return $session->pull(self::SESSION_KEY);
    }

    /** Whether a pulled intent lets this user link this provider now. */
    public static function allows(mixed $intent, string $provider, Authenticatable $user): bool
    {
        return is_array($intent)
            && ($intent['provider'] ?? null) === $provider
            && ($intent['user_id'] ?? null) === (string) $user->getAuthIdentifier()
            && ($intent['password'] ?? null) === self::passwordVersion($user)
            && ($intent['expires_at'] ?? 0) > now()->getTimestamp();
    }

    /** The link was asked for under this password; a new one ends the request. */
    private static function passwordVersion(Authenticatable $user): string
    {
        return hash('sha256', (string) $user->getAuthPassword());
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }
}
