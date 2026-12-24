<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Names the account a login attempt is aimed at, for per-account rate limits.
 *
 * The typed text is not enough: a database collation can treat two different
 * strings as the same email, so each spelling would get its own budget
 * (GHSA-j2hx-42rj-gx4f). The database therefore decides which account it is,
 * and the text is used only when no account matches.
 */
final class LoginThrottleKey
{
    /** Empty when the identifier is missing or not a string. */
    public static function for(string $column, mixed $identifier): string
    {
        if (! is_string($identifier) || $identifier === '') {
            return '';
        }

        try {
            $user = Auth::createUserProvider(config('auth.guards.'.Auth::getDefaultDriver().'.provider'))
                ?->retrieveByCredentials([$column => $identifier]);
        } catch (QueryException) {
            $user = null;
        }

        return $user !== null
            ? 'user:'.$user->getAuthIdentifier()
            : Str::transliterate(Str::lower($identifier));
    }
}
