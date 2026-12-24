<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Actions;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\User as ProviderUser;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\SocialLogin\DTOs\SocialIdentityDTO;
use Lvntr\StarterKit\Domain\SocialLogin\Exceptions\SocialLoginException;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Throwable;
use UnexpectedValueException;

/**
 * Action: Turn the provider's callback request into the person it vouches for.
 *
 * Socialite checks the state and the PKCE verifier and exchanges the code.
 */
class ReadSocialIdentityAction extends BaseAction
{
    public const MESSAGE_CANCELLED = 'sk-auth.social_login.cancelled';

    public const MESSAGE_FAILED = 'sk-auth.social_login.failed';

    /** Length of `sk_social_accounts.provider_user_id`; a cut id could be someone else's. */
    private const MAX_ID_LENGTH = 191;

    private const MAX_TEXT_LENGTH = 255;

    /** Raw answer keys of the first and last name. GitHub only has a full name. */
    private const NAME_KEYS = [
        'google' => ['given_name', 'family_name'],
        'microsoft' => ['givenName', 'surname'],
    ];

    /**
     * @throws SocialLoginException
     */
    public function execute(Request $request, string $provider): SocialIdentityDTO
    {
        if ($request->has('error')) {
            $request->session()->forget(['state', 'code_verifier']);

            throw $this->refusedByProvider($request->input('error'), $provider);
        }

        try {
            $user = SocialProviders::driver($provider)->user();

            return $user instanceof ProviderUser
                ? $this->identity($provider, $user)
                : throw new UnexpectedValueException('The provider returned an unexpected user type.');
        } catch (Throwable $e) {
            throw SocialLoginException::failed($provider, $e);
        }
    }

    private function refusedByProvider(mixed $error, string $provider): SocialLoginException
    {
        $cancelled = $error === 'access_denied';

        Log::log($cancelled ? 'info' : 'warning', 'starter-kit: the provider refused a social login.', [
            'provider' => $provider,
            // Anyone can call this address, so only a well-formed OAuth code is logged.
            'error' => is_string($error) && preg_match('/\A[a-z_]{1,64}\z/', $error) === 1 ? $error : null,
        ]);

        return new SocialLoginException($cancelled ? self::MESSAGE_CANCELLED : self::MESSAGE_FAILED, $provider);
    }

    private function identity(string $provider, ProviderUser $user): SocialIdentityDTO
    {
        // GitHub sends an integer, which MySQL would compare with the column numerically.
        // The property, not getId(): its docblock promises a string.
        $id = is_int($user->id) || is_string($user->id) ? (string) $user->id : '';

        if ($id === '' || mb_strlen($id) > self::MAX_ID_LENGTH) {
            throw new UnexpectedValueException('The provider sent no usable user id.');
        }

        $email = trim(is_string($user->getEmail()) ? $user->getEmail() : '');
        [$firstName, $lastName] = $this->names($provider, $user);

        return new SocialIdentityDTO(
            provider: $provider,
            id: $id,
            email: $email === '' || mb_strlen($email) > self::MAX_TEXT_LENGTH ? null : $email,
            firstName: $firstName,
            lastName: $lastName,
        );
    }

    /**
     * @return array{string, string}
     */
    private function names(string $provider, ProviderUser $user): array
    {
        $raw = (array) $user->getRaw();
        $names = array_map(
            fn (string $key): string => $this->text($raw[$key] ?? null),
            self::NAME_KEYS[$provider] ?? [],
        );

        if (implode('', $names) !== '') {
            return [$names[0], $names[1]];
        }

        $name = $this->text($user->getName());

        return str_contains($name, ' ')
            ? [Str::beforeLast($name, ' '), Str::afterLast($name, ' ')]
            : [$name, ''];
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, self::MAX_TEXT_LENGTH) : '';
    }
}
