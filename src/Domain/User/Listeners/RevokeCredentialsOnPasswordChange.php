<?php

namespace Lvntr\StarterKit\Domain\User\Listeners;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Lvntr\StarterKit\Domain\User\Actions\RevokeUserAccessAction;
use Throwable;

/**
 * The profile-screen twin of RevokeCredentialsOnPasswordReset: a user who
 * changes their own password drops every OAuth token and every other session.
 * The session they are changing it from stays, and so do their passkeys and
 * linked social accounts.
 *
 * Hooked on Fortify's event rather than in the app-owned UpdateUserPassword
 * action, so existing installs get it on `composer update`. Not queued, for the
 * reason documented on the reset listener.
 */
class RevokeCredentialsOnPasswordChange
{
    public function __construct(private readonly RevokeUserAccessAction $revoker) {}

    public function handle(PasswordUpdatedViaController $event): void
    {
        $user = $this->userOf($event);

        if (! $user instanceof Authenticatable) {
            return;
        }

        try {
            $this->revoker->executeForCredentialRotation(
                $user,
                RevokeUserAccessAction::TRIGGER_PASSWORD_CHANGED,
                request()->hasSession() ? request()->session()->getId() : null,
                dropLoginMethods: false,
            );
        } catch (Throwable $e) {
            // The password change has already committed; never turn it into a 500.
            Log::warning('starter-kit: credentials could not be revoked after a password change.', [
                'reason' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Untyped in Fortify, so read as what it really is.
     */
    private function userOf(PasswordUpdatedViaController $event): mixed
    {
        return $event->user;
    }
}
