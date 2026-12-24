<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable as FortifyRedirect;
use Laravel\Fortify\LoginRateLimiter;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;

/**
 * Fortify's two-factor step for a user the provider already identified, so the
 * rule for who gets the challenge stays Fortify's.
 */
class RedirectIfTwoFactorAuthenticatable extends FortifyRedirect
{
    public function __construct(
        StatefulGuard $guard,
        LoginRateLimiter $limiter,
        private readonly Authenticatable $user,
        private readonly SocialAccount $account,
    ) {
        parent::__construct($guard, $limiter);
    }

    protected function validateCredentials($request)
    {
        return $this->user;
    }

    protected function twoFactorChallengeResponse($request, $user)
    {
        $response = parent::twoFactorChallengeResponse($request, $user);

        // Fortify reads it from the request: ?remember=1 on the callback would
        // open a remembered session after the challenge.
        $request->session()->put('login.remember', false);

        // After the parent: its event drops what an earlier challenge left.
        SocialTwoFactorChallenge::put($request->session(), $this->account);

        return $response;
    }
}
