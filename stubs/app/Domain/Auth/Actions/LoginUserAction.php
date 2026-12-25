<?php

namespace App\Domain\Auth\Actions;

use App\Domain\Auth\DTOs\LoginDTO;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;

/**
 * Action: Authenticate a user via API credentials.
 *
 * Returns a discriminated result:
 *   - ['kind' => 'token', 'user' => $user, 'token' => $token]
 *   - ['kind' => 'requires_verification', 'user' => $user]
 *   - ['kind' => 'requires_two_factor', 'challenge' => $uuid]
 *   - null on failed authentication.
 *
 * The access token is only issued when the user has cleared every gate
 * (active status, verified email if required, 2FA challenge if required).
 *
 * @return array{kind: string, user?: User, token?: string, challenge?: string}|null
 */
class LoginUserAction extends BaseAction
{
    /**
     * Challenge TTL for the API 2FA flow.
     *
     * Public because TwoFactorChallengeAction reuses it for the companion claim
     * key: that claim has to outlive the payload it guards, and deriving both
     * TTLs from ONE constant is what guarantees it. The claim is always written
     * later than the payload, so an equal TTL already expires later.
     */
    public const TWO_FACTOR_CHALLENGE_TTL = 300; // seconds (5 min)

    /**
     * @return array{kind: string, user?: User, token?: string, challenge?: string}|null
     */
    public function execute(LoginDTO $dto): ?array
    {
        // Not attempt(): that is a full sign-in. It would record a login before the
        // checks below, and the logout after it would end the user's remembered
        // browser sessions.
        if (! Auth::once($dto->credentials())) {
            return null;
        }

        /** @var User $user */
        $user = Auth::user();

        // Block non-active accounts (inactive, banned) — the credential check
        // must not be enough to obtain a token if the account is disabled.
        if ($user->status !== 'active') {
            Auth::forgetUser();

            return null;
        }

        // Email verification gate.
        if (Features::enabled(Features::emailVerification()) && ! $user->hasVerifiedEmail()) {
            Auth::forgetUser();

            return [
                'kind' => 'requires_verification',
                'user' => $user,
            ];
        }

        // Two-factor gate — issue a short-lived challenge id and require a
        // second request with a valid TOTP code or recovery code before a
        // token is issued.
        if ($this->requiresTwoFactor($user)) {
            $challenge = (string) Str::uuid();

            // Two keys, so an app that updated only one of the two actions keeps its
            // API sign-in. Written first and kept longer: it outlives the user id.
            Cache::put(
                self::challengeKey($challenge).':password',
                self::passwordFingerprint($user),
                self::TWO_FACTOR_CHALLENGE_TTL + 60,
            );
            Cache::put(self::challengeKey($challenge), $user->getKey(), self::TWO_FACTOR_CHALLENGE_TTL);

            Auth::forgetUser();

            return [
                'kind' => 'requires_two_factor',
                'challenge' => $challenge,
            ];
        }

        event(new Login(Auth::getDefaultDriver(), $user, false));

        $token = $user->createToken('auth-token')->accessToken;

        return [
            'kind' => 'token',
            'user' => $user,
            'token' => $token,
        ];
    }

    public static function challengeKey(string $challenge): string
    {
        return "api:2fa_challenge:{$challenge}";
    }

    /**
     * Binds a challenge to the password it was issued for, so a password change
     * ends it. Keyed: the cache never holds the password hash itself.
     */
    public static function passwordFingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }

    /**
     * Companion key that marks a challenge as CLAIMED by one redeemer.
     *
     * Deliberately a second key rather than a flag inside the payload. The
     * payload above is written with put() — last write wins, no claim
     * semantics, and reading it cannot tell you whether anyone else read it
     * too. The claim key is written with Cache::add() instead: add-if-absent,
     * implemented atomically by the store, and it reports which caller created
     * it. That report is the only thing that can serialize two concurrent
     * redemptions of the same challenge. See TwoFactorChallengeAction.
     */
    public static function challengeClaimKey(string $challenge): string
    {
        return "api:2fa_challenge_claimed:{$challenge}";
    }

    private function requiresTwoFactor(User $user): bool
    {
        return Features::enabled(Features::twoFactorAuthentication())
            && $user->two_factor_secret !== null
            && $user->two_factor_confirmed_at !== null;
    }
}
