<?php

namespace Lvntr\StarterKit\Support;

use Laravel\Passkeys\Contracts\PasskeyUser;

final class PasskeySupport
{
    /**
     * Whether the user model can own passkeys. Without the contract the
     * feature stays off and the settings screen hides its switch.
     */
    public static function supported(): bool
    {
        // Same model lookup as FortifyServiceProvider::passkeyUserModel().
        $guard = config('fortify.guard', config('auth.defaults.guard', 'web'));
        $provider = config("auth.guards.{$guard}.provider", 'users');
        $model = config("auth.providers.{$provider}.model", config('auth.providers.users.model'));

        return is_string($model) && is_a($model, PasskeyUser::class, true);
    }
}
