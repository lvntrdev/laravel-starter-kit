<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin;

use GuzzleHttp\RequestOptions;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\ProviderInterface;
use Laravel\Socialite\Two\User;

/**
 * Microsoft Entra ID (work, school and personal accounts), which Socialite does
 * not ship. Loads only when laravel/socialite is installed.
 */
class MicrosoftProvider extends AbstractProvider implements ProviderInterface
{
    /** Accounts of any organization, and personal ones. */
    public const DEFAULT_TENANT = 'common';

    protected $scopeSeparator = ' ';

    protected $scopes = ['openid', 'profile', 'User.Read'];

    private string $tenant = self::DEFAULT_TENANT;

    /**
     * Throws on a malformed tenant: falling back to "common" would let accounts
     * of every other organization in.
     */
    public function setTenant(string $tenant): static
    {
        if (preg_match(SocialProviders::MICROSOFT_TENANT_PATTERN, $tenant) !== 1) {
            throw new InvalidArgumentException('The Microsoft tenant is not valid.');
        }

        $this->tenant = $tenant;

        return $this;
    }

    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase($this->endpoint('authorize'), $state);
    }

    protected function getTokenUrl()
    {
        return $this->endpoint('token');
    }

    protected function getUserByToken($token)
    {
        $response = $this->getHttpClient()->get('https://graph.microsoft.com/v1.0/me', [
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
        ]);

        return (array) json_decode((string) $response->getBody(), true);
    }

    protected function mapUserToObject(array $user)
    {
        return (new User)->setRaw($user)->map([
            'id' => Arr::get($user, 'id'),
            'name' => Arr::get($user, 'displayName'),
            'givenName' => Arr::get($user, 'givenName'),
            'surname' => Arr::get($user, 'surname'),
            'email' => Arr::get($user, 'mail') ?: Arr::get($user, 'userPrincipalName'),
        ]);
    }

    private function endpoint(string $name): string
    {
        return "https://login.microsoftonline.com/{$this->tenant}/oauth2/v2.0/{$name}";
    }
}
