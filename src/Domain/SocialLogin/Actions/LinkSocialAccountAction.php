<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Actions;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\SocialLogin\DTOs\SocialIdentityDTO;
use Lvntr\StarterKit\Domain\SocialLogin\Exceptions\SocialLoginException;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Throwable;

/**
 * Action: Link a provider account to a user. One provider account belongs to one
 * user, and a user has at most one account per provider.
 *
 * All or nothing: a link that cannot be audited is not made.
 */
class LinkSocialAccountAction extends BaseAction
{
    /** The success message. */
    public const MESSAGE_LINKED = 'sk-auth.social_login.linked';

    /** No valid SocialLinkIntent, or the account changed while the user was at the provider. */
    public const MESSAGE_LINK_EXPIRED = 'sk-auth.social_login.link_expired';

    public const MESSAGE_TAKEN = 'sk-auth.social_login.taken';

    public const MESSAGE_ALREADY_LINKED = 'sk-auth.social_login.already_linked';

    /**
     * @throws SocialLoginException
     */
    public function execute(Authenticatable $user, SocialIdentityDTO $identity): void
    {
        $userId = (string) $user->getAuthIdentifier();

        try {
            DB::transaction(function () use ($user, $userId, $identity): void {
                // A password reset removes every link. One that lands while the
                // user is at the provider must not be followed by a new link, so
                // the row is locked and has to carry the password it had then.
                $current = User::query()->lockForUpdate()->find($userId);

                if ($current === null || $current->getAuthPassword() !== $user->getAuthPassword()) {
                    throw new SocialLoginException(self::MESSAGE_LINK_EXPIRED, $identity->provider);
                }

                if ($this->isLinked($userId, $identity)) {
                    return;
                }

                SocialAccount::query()->create([
                    'user_id' => $userId,
                    'provider' => $identity->provider,
                    'provider_user_id' => $identity->id,
                    'email' => $identity->email,
                ]);
            });
        } catch (SocialLoginException $e) {
            throw $e;
        } catch (UniqueConstraintViolationException $e) {
            // Another request linked it between the check and the insert.
            if (! $this->isLinked($userId, $identity)) {
                throw SocialLoginException::failed($identity->provider, $e);
            }
        } catch (Throwable $e) {
            throw SocialLoginException::failed($identity->provider, $e);
        }
    }

    /**
     * Whether this very link exists already.
     *
     * @throws SocialLoginException when another link stands in the way
     */
    private function isLinked(string $userId, SocialIdentityDTO $identity): bool
    {
        $owner = SocialAccount::query()
            ->where('provider', $identity->provider)
            ->where('provider_user_id', $identity->id)
            ->value('user_id');

        if ($owner !== null) {
            return (string) $owner === $userId
                ?: throw new SocialLoginException(self::MESSAGE_TAKEN, $identity->provider);
        }

        if (SocialAccount::query()->where('user_id', $userId)->where('provider', $identity->provider)->exists()) {
            throw new SocialLoginException(self::MESSAGE_ALREADY_LINKED, $identity->provider);
        }

        return false;
    }
}
