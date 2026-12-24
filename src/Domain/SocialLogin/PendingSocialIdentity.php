<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Domain\SocialLogin\DTOs\SocialIdentityDTO;

/**
 * A provider account without an owner here, kept in the session until its
 * holder sends the register form.
 *
 * On a shared computer the next person could otherwise register with it, so it
 * expires, and only the form that showed it (and so carries its token) can use
 * it. Opening the login page or signing in drops it.
 */
final class PendingSocialIdentity
{
    public const SESSION_KEY = 'social_login.pending';

    /** The register form field that carries the token. */
    public const TOKEN_FIELD = 'social_token';

    public const LIFETIME_MINUTES = 10;

    public static function put(Session $session, SocialIdentityDTO $identity): void
    {
        $session->put(self::SESSION_KEY, [
            ...$identity->toArray(),
            'token' => Str::random(40),
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
        ]);
    }

    /**
     * What the register form needs; never the provider's id.
     *
     * @return array{label: string, email: string|null, first_name: string, last_name: string, token: string}|null
     */
    public static function forForm(Session $session): ?array
    {
        $pending = self::read($session);

        return $pending === null ? null : [
            'label' => SocialProviders::label($pending['provider']),
            'email' => $pending['email'],
            'first_name' => $pending['first_name'],
            'last_name' => $pending['last_name'],
            'token' => $pending['token'],
        ];
    }

    /** The identity, removed from the session, when the token is the one it was given. */
    public static function claim(Session $session, mixed $token): ?SocialIdentityDTO
    {
        $pending = self::read($session);

        if ($pending === null || ! is_string($token) || ! hash_equals($pending['token'], $token)) {
            return null;
        }

        self::forget($session);

        return SocialIdentityDTO::fromArray($pending);
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * Null when missing, expired, or its provider was switched off meanwhile.
     *
     * @return array{provider: string, id: string, email: string|null, first_name: string, last_name: string, token: string, expires_at: int}|null
     */
    private static function read(Session $session): ?array
    {
        $pending = $session->get(self::SESSION_KEY);

        return is_array($pending)
            && $pending['expires_at'] > now()->getTimestamp()
            && in_array($pending['provider'], SocialProviders::enabled(), true)
                ? $pending
                : null;
    }
}
