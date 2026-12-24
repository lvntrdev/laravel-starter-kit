<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Exceptions\HttpResponseException;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\ReadSocialIdentityAction;
use Lvntr\StarterKit\Domain\SocialLogin\Exceptions\SocialLoginException;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Http\Middleware\EnsureUserIsActive;

/**
 * Which link opened the two-factor challenge that waits in this session.
 *
 * Fortify only remembers the user. The visitor is still a guest then, so no
 * session purge reaches them: without a second look, a link that was removed
 * meanwhile (unlinked, password reset) would still let them in.
 */
final class SocialTwoFactorChallenge
{
    public const SESSION_KEY = 'social_login.challenge';

    public static function put(Session $session, SocialAccount $account): void
    {
        $session->put(self::SESSION_KEY, ['id' => $account->getKey(), 'provider' => $account->provider]);
    }

    /** Every new challenge starts without one: a password sign-in has no link to check. */
    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * Runs before Fortify reads the code: a refusal after that would already
     * have used up the visitor's recovery code.
     *
     * @throws HttpResponseException when the link no longer admits them
     */
    public static function check(Session $session): void
    {
        $challenge = $session->get(self::SESSION_KEY);

        if ($challenge === null || ! $session->has('login.id')) {
            return;
        }

        $account = SocialAccount::query()
            ->whereKey($challenge['id'])
            ->where('user_id', (string) $session->get('login.id'))
            ->first();

        if (in_array($challenge['provider'], SocialProviders::enabled(), true)
            && EnsureUserIsActive::maySignIn($account?->user()->first())) {
            return;
        }

        $session->forget([self::SESSION_KEY, 'login.id', 'login.remember']);

        $refusal = new SocialLoginException(ReadSocialIdentityAction::MESSAGE_FAILED, $challenge['provider']);

        throw new HttpResponseException(redirect()->route('login')->with('status', $refusal->getMessage()));
    }
}
