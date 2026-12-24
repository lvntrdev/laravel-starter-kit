<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\SocialLogin\DTOs\SocialIdentityDTO;
use Lvntr\StarterKit\Domain\SocialLogin\Exceptions\SocialLoginException;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Lvntr\StarterKit\Domain\SocialLogin\RedirectIfTwoFactorAuthenticatable;
use Lvntr\StarterKit\Http\Middleware\EnsureUserIsActive;
use Symfony\Component\HttpFoundation\Response;

/**
 * Action: Sign a guest in with a linked provider account, or send an unknown
 * person to the register form.
 *
 * The account is found by the provider's id only. An email match is neither used
 * nor reported: it would let whoever holds that address at the provider in.
 */
class SocialSignInAction extends BaseAction
{
    /** Shown to every unlinked person while registration is closed. */
    public const MESSAGE_UNKNOWN = 'sk-auth.social_login.unknown';

    /** The linked user is not active, or is deleted. */
    public const MESSAGE_INACTIVE = EnsureUserIsActive::MESSAGE_KEY;

    public function __construct(
        private readonly StatefulGuard $guard,
        private readonly SettingService $settings,
    ) {}

    /**
     * @throws SocialLoginException
     */
    public function execute(Request $request, SocialIdentityDTO $identity): Response
    {
        $account = SocialAccount::query()
            ->where('provider', $identity->provider)
            ->where('provider_user_id', $identity->id)
            ->first();

        if ($account === null) {
            return $this->register($request, $identity);
        }

        $user = $account->user()->first();

        // Before anything is written to the session.
        if (! EnsureUserIsActive::maySignIn($user)) {
            throw new SocialLoginException(self::MESSAGE_INACTIVE, $identity->provider);
        }

        $account->update(['last_used_at' => now()]);

        $login = fn (): RedirectResponse => $this->login($request, $user);

        // Off means its routes are gone, so a leftover secret must not lead there.
        if (! Features::enabled(Features::twoFactorAuthentication())) {
            return $login();
        }

        return app()->makeWith(RedirectIfTwoFactorAuthenticatable::class, ['user' => $user, 'account' => $account])->handle($request, $login);
    }

    private function login(Request $request, Authenticatable $user): RedirectResponse
    {
        $this->guard->login($user);
        $request->session()->regenerate();

        return redirect()->intended(Fortify::redirects('login'));
    }

    private function register(Request $request, SocialIdentityDTO $identity): RedirectResponse
    {
        if (! $this->registrationOpen()) {
            throw new SocialLoginException(self::MESSAGE_UNKNOWN, $identity->provider);
        }

        // A new session id, as on sign-in: whoever knew the old one could
        // otherwise finish the registration with this person's account.
        $request->session()->regenerate();
        PendingSocialIdentity::put($request->session(), $identity);

        return redirect()->route('register');
    }

    /** The setting is read as well: the feature list is only rebuilt once per process. */
    private function registrationOpen(): bool
    {
        return Features::enabled(Features::registration())
            && (string) $this->settings->getValue('auth.registration', '1') === '1'
            && Route::has('register');
    }
}
