<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;

class UpdateLastLogin
{
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        // An admin signing in as this user is not the user's own login.
        if (request()->hasSession() && ImpersonationSession::isActive()) {
            return;
        }

        $event->user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => request()->ip(),
        ])->saveQuietly();
    }
}
