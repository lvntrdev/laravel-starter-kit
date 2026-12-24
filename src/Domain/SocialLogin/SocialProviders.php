<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin;

use InvalidArgumentException;
use Laravel\Socialite\SocialiteManager;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\GoogleProvider;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Throwable;

/**
 * The providers a user can sign in with, configured in Settings > Security.
 *
 * laravel/socialite is optional: its classes are only named here, and loaded by
 * driver(). Client secrets are read from the settings store on every call and
 * never written to config, where `config:cache` would put them on disk.
 */
final class SocialProviders
{
    public const SETTINGS_GROUP = 'social_login';

    /**
     * A named audience, a directory GUID or a domain name; the value goes into a
     * URL. Kept here because loading MicrosoftProvider needs laravel/socialite.
     */
    public const MICROSOFT_TENANT_PATTERN = '/\A(?:common|organizations|consumers|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59}))\z/i';

    private const TIMEOUT_SECONDS = 10;

    /** @var array<string, array{label: string, icon: string, class: class-string<AbstractProvider>}> */
    private const CATALOGUE = [
        'google' => ['label' => 'Google', 'icon' => 'pi pi-google', 'class' => GoogleProvider::class],
        'github' => ['label' => 'GitHub', 'icon' => 'pi pi-github', 'class' => GithubProvider::class],
        'microsoft' => ['label' => 'Microsoft', 'icon' => 'pi pi-microsoft', 'class' => MicrosoftProvider::class],
    ];

    /**
     * Every provider the kit knows, whatever its state.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }

    public static function label(string $key): string
    {
        return self::entry($key)['label'];
    }

    public static function icon(string $key): string
    {
        return self::entry($key)['icon'];
    }

    /** The address to register at the provider; it follows the host of the request. */
    public static function callbackUrl(string $key): string
    {
        self::entry($key);

        return url("/auth/{$key}/callback");
    }

    /** Whether laravel/socialite is installed. */
    public static function supported(): bool
    {
        return class_exists(SocialiteManager::class);
    }

    /**
     * Providers a visitor can use now: supported, switched on, id and secret
     * filled. An unreadable settings store means none.
     *
     * @return list<string>
     */
    public static function enabled(): array
    {
        if (! self::supported()) {
            return [];
        }

        try {
            $settings = self::settings();
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(
            self::keys(),
            static fn (string $key): bool => ($settings["{$key}_enabled"] ?? '0') === '1'
                && filled($settings["{$key}_client_id"] ?? null)
                && filled($settings["{$key}_client_secret"] ?? null),
        ));
    }

    /**
     * A fresh provider for this request, with state and PKCE.
     *
     * @throws InvalidArgumentException When the provider is unknown or not enabled.
     */
    public static function driver(string $key): AbstractProvider
    {
        $entry = self::entry($key);

        if (! in_array($key, self::enabled(), true)) {
            throw new InvalidArgumentException("Social login provider [{$key}] is not enabled.");
        }

        $settings = self::settings();

        $provider = app(SocialiteManager::class)->buildProvider($entry['class'], [
            'client_id' => $settings["{$key}_client_id"],
            'client_secret' => $settings["{$key}_client_secret"],
            'redirect' => self::callbackUrl($key),
            'guzzle' => ['timeout' => self::TIMEOUT_SECONDS],
        ]);

        if ($provider instanceof MicrosoftProvider && filled($settings['microsoft_tenant'] ?? null)) {
            $provider->setTenant($settings['microsoft_tenant']);
        }

        return $provider->enablePKCE();
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(): array
    {
        return app(SettingService::class)->getGroup(self::SETTINGS_GROUP);
    }

    /**
     * @return array{label: string, icon: string, class: class-string<AbstractProvider>}
     */
    private static function entry(string $key): array
    {
        return self::CATALOGUE[$key]
            ?? throw new InvalidArgumentException("Unknown social login provider [{$key}].");
    }
}
