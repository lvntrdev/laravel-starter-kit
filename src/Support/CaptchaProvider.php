<?php

namespace Lvntr\StarterKit\Support;

use Lvntr\StarterKit\Domain\Setting\SettingService;

/**
 * Which CAPTCHA provider the server verifies against.
 *
 * The decision is SERVER-SIDE ONLY — settings row, then config, then the
 * Turnstile default. It is never derived from request input or from which
 * token field a client happened to send: letting the client pick would let an
 * attacker steer verification to whichever provider it can satisfy.
 *
 * Every caller (TurnstileRule, the SecurityHeaders CSP, the Inertia shared
 * prop) runs on hot paths — SecurityHeaders on EVERY response — so current()
 * must never throw: an exception here would take the whole site down.
 */
class CaptchaProvider
{
    public const TURNSTILE = 'turnstile';

    public const RECAPTCHA = 'recaptcha';

    public const VALUES = [self::TURNSTILE, self::RECAPTCHA];

    /**
     * The active provider, always a member of VALUES.
     *
     * Resolution: settings `turnstile.provider` → config
     * `services.turnstile.provider` → `turnstile`. A null / empty settings
     * value counts as "not set" and falls through to config; any other value
     * outside VALUES (including a non-string) resolves to `turnstile`.
     */
    public static function current(): string
    {
        $value = self::fromSettings() ?? config('services.turnstile.provider');

        return is_string($value) && in_array($value, self::VALUES, true)
            ? $value
            : self::TURNSTILE;
    }

    /**
     * The settings-row value, or null when absent or unreadable.
     *
     * The read is cached by SettingService. A missing settings table (DB-less
     * tests, the installer before migrations) or any other failure falls
     * through to config instead of propagating.
     */
    private static function fromSettings(): mixed
    {
        try {
            $value = app(SettingService::class)->getValue('turnstile.provider');
        } catch (\Throwable) {
            return null;
        }

        return $value === '' ? null : $value;
    }
}
