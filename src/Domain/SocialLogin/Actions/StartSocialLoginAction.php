<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Actions;

use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\SocialLogin\Exceptions\SocialLoginException;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Throwable;

/**
 * Action: Put a fresh state and PKCE verifier in the session and return the
 * provider's consent page.
 */
class StartSocialLoginAction extends BaseAction
{
    /**
     * @throws SocialLoginException e.g. when the stored Microsoft tenant is not valid
     */
    public function execute(string $provider): string
    {
        try {
            return SocialProviders::driver($provider)->redirect()->getTargetUrl();
        } catch (Throwable $e) {
            throw SocialLoginException::failed($provider, $e);
        }
    }
}
