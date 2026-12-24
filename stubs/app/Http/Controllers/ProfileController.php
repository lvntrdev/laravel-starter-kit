<?php

namespace App\Http\Controllers;

use App\Domain\Media\Actions\ClearMediaAction;
use App\Domain\Media\Actions\UploadMediaAction;
use App\Domain\Session\Actions\PurgeOtherSessionsAction;
use App\Domain\Session\Queries\UserSessionsQuery;
use App\Http\Requests\DestroySessionsRequest;
use App\Http\Requests\UploadAvatarRequest;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;

/**
 * User profile controller.
 *
 * Handles profile page, avatar, logout, and browser sessions.
 *
 * This controller is intentionally thin:
 *   - Validation → FormRequest
 *   - Read queries → Query
 *   - Business logic → Action
 */
class ProfileController extends Controller
{
    /**
     * Display the profile page.
     */
    public function index(): Response
    {
        $user = Auth::user();

        return Inertia::render('Profile/Index', [
            'timezones' => \DateTimeZone::listIdentifiers(),
            'twoFactorEnabled' => ! is_null($user->two_factor_secret),
            'twoFactorConfirmed' => ! is_null($user->two_factor_confirmed_at),
            'twoFactorConfirmedAt' => $user->two_factor_confirmed_at
                ? Carbon::parse($user->two_factor_confirmed_at)->toIso8601String()
                : null,
            'passkeys' => Features::enabled(Features::passkeys()) ? $this->passkeys($user) : null,
        ]);
    }

    /**
     * The user's passkeys, newest first. Fields are picked by hand: the model
     * does not hide `credential`, so it must never be serialized to the page.
     *
     * @return list<array{id: int, name: string, authenticator: string|null, created_at: string|null, last_used_at: string|null}>
     */
    private function passkeys(User $user): array
    {
        return $user->passkeys()
            ->latest()
            ->latest('id')
            ->get()
            ->map(fn (Passkey $passkey): array => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Log the user out and invalidate the session.
     */
    public function logout(Request $request): RedirectResponse
    {
        // While impersonating, logout() would rotate the TARGET's remember token and
        // sign them out of their own devices; end only this browser session.
        if (ImpersonationSession::isActive()) {
            Auth::guard('web')->logoutCurrentDevice();
        } else {
            Auth::guard('web')->logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Upload avatar for the authenticated user.
     */
    public function uploadAvatar(UploadAvatarRequest $request, UploadMediaAction $action): ApiResponse
    {
        $user = $request->user();
        $action->execute($user, $request, 'avatar');

        return to_api(['avatar_url' => $user->refresh()->avatar_url], 'Avatar uploaded successfully.');
    }

    /**
     * Delete avatar for the authenticated user.
     */
    public function deleteAvatar(Request $request, ClearMediaAction $action): ApiResponse|JsonResponse
    {
        $action->execute($request->user(), 'avatar');

        return to_api(status: 204);
    }

    /**
     * Get the current browser sessions for the authenticated user.
     */
    public function sessions(Request $request, UserSessionsQuery $query): ApiResponse
    {
        return to_api($query->get(
            $request->user()->getAuthIdentifier(),
            $request->session()->getId(),
        ));
    }

    /**
     * Log out from other browser sessions.
     */
    public function destroySessions(DestroySessionsRequest $request, PurgeOtherSessionsAction $action): ApiResponse
    {
        $action->execute(
            $request->user(),
            $request->input('password'),
            $request->session()->getId(),
        );

        return to_api(null, __('Other browser sessions have been logged out.'));
    }
}
