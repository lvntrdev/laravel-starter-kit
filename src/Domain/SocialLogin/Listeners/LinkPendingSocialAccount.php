<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Listeners;

use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Log;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\LinkSocialAccountAction;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Throwable;

/**
 * Link the provider account that led to the register form to the new user.
 *
 * On the framework event, so the app's own CreateNewUser stays as it is. Not
 * queued: the identity lives in the session. The account already exists, so
 * whatever goes wrong here leaves it unlinked and never breaks the registration.
 */
class LinkPendingSocialAccount
{
    public function __construct(private readonly LinkSocialAccountAction $linker) {}

    public function handle(Registered $event): void
    {
        $request = request();

        // An API registration has no session.
        if (! $request->hasSession()) {
            return;
        }

        try {
            $identity = PendingSocialIdentity::claim(
                $request->session(),
                $request->input(PendingSocialIdentity::TOKEN_FIELD),
            );

            if ($identity !== null) {
                $this->linker->execute($event->user, $identity);
            }
        } catch (Throwable $e) {
            Log::warning('starter-kit: a new user was registered without the social account.', [
                'user_id' => $event->user->getAuthIdentifier(),
                'reason' => $e::class,
            ]);
        }
    }
}
