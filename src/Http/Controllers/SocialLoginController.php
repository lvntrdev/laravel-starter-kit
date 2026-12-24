<?php

namespace Lvntr\StarterKit\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Fortify;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\LinkSocialAccountAction;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\ReadSocialIdentityAction;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\SocialSignInAction;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\StartSocialLoginAction;
use Lvntr\StarterKit\Domain\SocialLogin\Exceptions\SocialLoginException;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\Queries\SocialAccountsQuery;
use Lvntr\StarterKit\Domain\SocialLogin\SocialLinkIntent;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign in, register or link with a provider account (src/routes/social-login.php).
 *
 * One callback address serves all three. Which one it is depends on the session
 * alone, never on the request: signed in with a valid SocialLinkIntent links, a
 * guest without one signs in, everything else is refused.
 *
 * Refusals are flashed as `status` on the login page and as `error` in the
 * panel, the only flash each of them shows.
 */
class SocialLoginController extends Controller
{
    public function redirect(Request $request, StartSocialLoginAction $start, string $provider): RedirectResponse
    {
        $this->ensureEnabled($provider);

        if ($this->guard()->check()) {
            return redirect()->to(Fortify::redirects('login'));
        }

        // A link that was left half-way must not decide what this sign-in does.
        SocialLinkIntent::forget($request->session());

        try {
            return redirect()->away($start->execute($provider));
        } catch (SocialLoginException $e) {
            return $this->toLogin($e->getMessage());
        }
    }

    public function callback(
        Request $request,
        ReadSocialIdentityAction $reader,
        LinkSocialAccountAction $linker,
        SocialSignInAction $signIn,
        string $provider,
    ): Response {
        // First, so an intent is used up whatever happens next.
        $intent = SocialLinkIntent::pull($request->session());

        $this->ensureEnabled($provider);

        $user = $this->guard()->user();

        if ($user !== null) {
            try {
                if (! SocialLinkIntent::allows($intent, $provider, $user)) {
                    throw new SocialLoginException(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED, $provider);
                }

                $linker->execute($user, $reader->execute($request, $provider));
            } catch (SocialLoginException $e) {
                return $this->toProfile('error', $e->getMessage());
            }

            return $this->toProfile('success', (string) __(LinkSocialAccountAction::MESSAGE_LINKED, [
                'provider' => SocialProviders::label($provider),
            ]));
        }

        try {
            if ($intent !== null) {
                throw new SocialLoginException(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED, $provider);
            }

            return $signIn->execute($request, $reader->execute($request, $provider));
        } catch (SocialLoginException $e) {
            return $this->toLogin($e->getMessage());
        }
    }

    public function accounts(Request $request, SocialAccountsQuery $accounts): ApiResponse
    {
        return ApiResponse::success($accounts->get($this->user($request)));
    }

    public function link(Request $request, StartSocialLoginAction $start, string $provider): ApiResponse
    {
        $this->ensureEnabled($provider);

        try {
            $url = $start->execute($provider);
        } catch (SocialLoginException $e) {
            throw ApiException::unprocessable($e->getMessage());
        }

        SocialLinkIntent::put($request->session(), $provider, $this->user($request));

        return ApiResponse::success(['url' => $url]);
    }

    /** Open for a provider that was switched off: its link must stay removable. */
    public function unlink(Request $request, string $provider): JsonResponse
    {
        $account = SocialAccount::query()
            ->where('user_id', (string) $this->user($request)->getAuthIdentifier())
            ->where('provider', $provider)
            ->first() ?? throw ApiException::notFound();

        // Through the model, for its audit row; both or neither.
        DB::transaction(fn () => $account->delete());

        return ApiResponse::noContent();
    }

    /**
     * Fortify's guard, the one a password sign-in uses. Not injected: sk:doctor
     * builds every controller, also where Fortify is not registered.
     */
    private function guard(): StatefulGuard
    {
        return app(StatefulGuard::class);
    }

    private function ensureEnabled(string $provider): void
    {
        abort_unless(in_array($provider, SocialProviders::enabled(), true), 404);
    }

    /** The panel tier guarantees a user. */
    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function toLogin(string $message): RedirectResponse
    {
        return redirect()->to(Route::has('login') ? route('login') : url('/login'))->with('status', $message);
    }

    // The profile page is consumer-owned (stubs), so its route may be gone.
    private function toProfile(string $flash, string $message): RedirectResponse
    {
        return redirect()->to(Route::has('profile') ? route('profile') : url('/profile'))->with($flash, $message);
    }
}
