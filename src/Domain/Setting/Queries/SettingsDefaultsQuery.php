<?php

namespace Lvntr\StarterKit\Domain\Setting\Queries;

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;
use Lvntr\StarterKit\Domain\FileManager\Concerns\ResolvesMediaModel;
use Lvntr\StarterKit\Domain\Setting\SystemBanner;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Lvntr\StarterKit\Support\CaptchaProvider;
use Lvntr\StarterKit\Support\PasskeySupport;
use Lvntr\StarterKit\Support\ThemeResolver;

/**
 * Query: Resolve settings with config fallbacks for each group.
 */
class SettingsDefaultsQuery
{
    use ResolvesMediaModel;

    /**
     * Get all settings groups with defaults.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return [
            'general' => $this->general(),
            'auth' => $this->auth(),
            'mail' => $this->mail(),
            'storage' => $this->storage(),
            'file_manager' => $this->fileManager(),
            'turnstile' => $this->turnstile(),
            'social_login' => $this->socialLogin(),
            'postman' => $this->postman(),
            'apidog' => $this->apidog(),
            'appearance' => $this->appearance(),
            'system_banner' => $this->systemBanner(),
            'storage_usage' => $this->storageUsage(),
        ];
    }

    /**
     * Appearance defaults: the admin-controlled global theme/accent/dark-mode/
     * sidebar plus resolved logo + favicon URLs. `logo_light` falls back to the
     * legacy `general.logo` for apps that set a logo before this group existed.
     *
     * The `theme` value is resolved against the two-layer theme model:
     *   - a stored RUNTIME theme (main/aura) is returned verbatim — runtime
     *     themes are switched live by `data-sk-theme`, so the stored DB value is
     *     authoritative regardless of the build marker;
     *   - any other stored value (a build-time custom theme, or empty) falls
     *     back to ThemeResolver::activeTheme() (marker → VITE_SK_THEME → `main`)
     *     so the UI shows what the build will actually use.
     *
     * `available_themes` is the full selectable set (runtime ∪ custom folders)
     * the Görünüm tab renders as cards; `runtime_themes` is the runtime subset
     * the tab uses to badge each card as instant vs. requires-rebuild. Both are
     * stripped from the unauthenticated global Inertia share — only the
     * permission-gated settings page needs them.
     *
     * @return array<string, mixed>
     */
    public function appearance(): array
    {
        $stored = Setting::getGroup('appearance');

        $logoLight = $stored['logo_light'] ?? null;
        // logo_light backward-compat: fall back to the legacy general.logo so
        // apps that already set a logo keep showing it under the new group.
        if (! $this->isFilled($logoLight)) {
            $logoLight = Setting::getValue('general.logo');
        }
        $logoDark = $stored['logo_dark'] ?? null;
        $favicon = $stored['favicon'] ?? null;

        $storedTheme = is_string($stored['theme'] ?? null) ? $stored['theme'] : '';

        return [
            'theme' => ThemeResolver::isRuntimeTheme($storedTheme)
                ? $storedTheme
                : ThemeResolver::activeTheme(),
            'available_themes' => ThemeResolver::availableThemes(),
            'runtime_themes' => ThemeResolver::RUNTIME_THEMES,
            'accent_color' => $stored['accent_color'] ?? 'default',
            'dark_mode_default' => ($stored['dark_mode_default'] ?? '0') === '1',
            'sidebar_style' => $stored['sidebar_style'] ?? 'colored',
            'logo_light_url' => $this->isFilled($logoLight) ? $this->publicUrl($logoLight) : null,
            'logo_dark_url' => $this->isFilled($logoDark) ? $this->publicUrl($logoDark) : null,
            'favicon_url' => $this->isFilled($favicon) ? $this->publicUrl($favicon) : null,
        ];
    }

    /**
     * The stored announcement as the settings form edits it, shown or not.
     *
     * @return array{enabled: bool, message: string|null, severity: string, dismissible: bool, starts_at: string|null, ends_at: string|null}
     */
    public function systemBanner(): array
    {
        $stored = Setting::getGroup(SystemBanner::SETTINGS_GROUP);

        return [
            'enabled' => ($stored['enabled'] ?? '0') === '1',
            'message' => $stored['message'] ?? null,
            'severity' => SystemBanner::severity($stored['severity'] ?? null),
            'dismissible' => ($stored['dismissible'] ?? '1') === '1',
            'starts_at' => $stored['starts_at'] ?? null,
            'ends_at' => $stored['ends_at'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function apidog(): array
    {
        $stored = Setting::getGroup('apidog');
        $accessToken = $stored['access_token'] ?? null;

        return [
            'project_id' => $stored['project_id'] ?? null,
            // Never expose the token; only tell the UI whether one exists.
            'access_token' => null,
            'access_token_is_set' => $this->isFilled($accessToken),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function postman(): array
    {
        $stored = Setting::getGroup('postman');
        $apiKey = $stored['api_key'] ?? null;

        return [
            'workspace_id' => $stored['workspace_id'] ?? null,
            'collection_id' => $stored['collection_id'] ?? null,
            // Never expose the key; only tell the UI whether one exists.
            'api_key' => null,
            'api_key_is_set' => $this->isFilled($apiKey),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function turnstile(): array
    {
        $stored = Setting::getGroup('turnstile');
        $secretKey = $stored['secret_key'] ?? config('services.turnstile.secret_key');

        return [
            'enabled' => ($stored['enabled'] ?? '0') === '1',
            'provider' => CaptchaProvider::current(),
            'site_key' => $stored['site_key'] ?? config('services.turnstile.site_key'),
            // Never expose the secret value; only tell the UI whether one exists.
            'secret_key' => null,
            'secret_key_is_set' => $this->isFilled($secretKey),
        ];
    }

    /**
     * `supported` is not a setting: it tells the screen whether laravel/socialite
     * is installed, without which no switch has an effect.
     *
     * @return array{supported: bool, providers: list<array{key: string, label: string, enabled: bool, client_id: string|null, client_secret_is_set: bool, callback_url: string}>, microsoft_tenant: string|null}
     */
    public function socialLogin(): array
    {
        $stored = Setting::getGroup(SocialProviders::SETTINGS_GROUP);

        return [
            'supported' => SocialProviders::supported(),
            'providers' => array_map(fn (string $key): array => [
                'key' => $key,
                'label' => SocialProviders::label($key),
                'enabled' => ($stored["{$key}_enabled"] ?? '0') === '1',
                'client_id' => $stored["{$key}_client_id"] ?? null,
                // Never expose the secret value; only tell the UI whether one exists.
                'client_secret_is_set' => $this->isFilled($stored["{$key}_client_secret"] ?? null),
                'callback_url' => SocialProviders::callbackUrl($key),
            ], SocialProviders::keys()),
            'microsoft_tenant' => $stored['microsoft_tenant'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fileManager(): array
    {
        $stored = Setting::getGroup('file_manager');

        $mimesRaw = $stored['accepted_mimes'] ?? null;
        if (is_string($mimesRaw)) {
            $decoded = json_decode($mimesRaw, true);
            $mimes = is_array($decoded) ? $decoded : [];
        } else {
            $mimes = is_array($mimesRaw) ? $mimesRaw : [];
        }

        // Strip BLOCKED_MIMES (SVG, HTML) from the stored list before
        // handing the payload to the admin UI — older installs may still
        // have them persisted from a previous seeder run, and the update
        // form now rejects them anyway.
        $blocked = ['image/svg+xml', 'image/svg', 'text/html', 'application/xhtml+xml'];
        $mimes = array_values(array_diff(array_map('strval', $mimes), $blocked));

        return [
            'max_size_mb' => (int) ($stored['max_size_mb'] ?? 10),
            'storage_quota_gb' => (int) ($stored['storage_quota_gb'] ?? 10),
            'accepted_mimes' => $mimes,
            'allow_video' => ($stored['allow_video'] ?? '0') === '1',
            'allow_audio' => ($stored['allow_audio'] ?? '0') === '1',
            'enable_trash' => ($stored['enable_trash'] ?? '1') === '1',
            'trash_retention_days' => (int) ($stored['trash_retention_days'] ?? 7),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function general(): array
    {
        $stored = Setting::getGroup('general');
        $defaultLanguages = implode(',', array_keys(config('app.languages', ['en' => 'English'])));

        $languages = explode(',', $stored['languages'] ?? $defaultLanguages);

        $logoPath = $stored['logo'] ?? null;

        return [
            'app_name' => $stored['app_name'] ?? config('app.name'),
            'timezone' => $stored['timezone'] ?? config('app.display_timezone'),
            'languages' => $languages,
            'logo_url' => $logoPath ? $this->publicUrl($logoPath) : null,
            'welcome_message' => $stored['welcome_message'] ?? null,
            'tagline' => $stored['tagline'] ?? null,
            'admin_email' => $stored['admin_email'] ?? config('mail.from.address'),
            'support_email' => $stored['support_email'] ?? null,
            // The configured default must remain a member of the active set;
            // fall back to the first active language otherwise.
            'default_language' => in_array($stored['default_language'] ?? null, $languages, true)
                ? $stored['default_language']
                : ($languages[0] ?? config('app.fallback_locale', 'en')),
            'currency' => $stored['currency'] ?? 'TRY',
            'date_format' => $stored['date_format'] ?? 'd.m.Y',
        ];
    }

    /**
     * Fallbacks for the newer keys deliberately mirror the pre-feature
     * behavior: throttle already active, no expiry, and the kit's
     * hardened password baseline — the old stub AppServiceProvider raised
     * Password::defaults() to min 10 + mixed case + numbers + symbols, so
     * existing installs that never saved the new fields keep that exact
     * policy after sk:update (no silent weakening).
     *
     * `passkeys` is the exception: a new way to sign in stays off until an
     * admin turns it on. `passkeys_supported` is not a setting; it tells the
     * screen whether the switch can have any effect.
     *
     * @return array<string, bool|int>
     */
    public function auth(): array
    {
        $stored = Setting::getGroup('auth');

        return [
            'registration' => ($stored['registration'] ?? '1') === '1',
            'email_verification' => ($stored['email_verification'] ?? '1') === '1',
            'two_factor' => ($stored['two_factor'] ?? '1') === '1',
            'password_reset' => ($stored['password_reset'] ?? '1') === '1',
            'login_throttle' => ($stored['login_throttle'] ?? '1') === '1',
            'password_min_length' => (int) ($stored['password_min_length'] ?? 10),
            'password_expiry_days' => (int) ($stored['password_expiry_days'] ?? 0),
            'password_require_mixed_case' => ($stored['password_require_mixed_case'] ?? '1') === '1',
            'password_require_numbers' => ($stored['password_require_numbers'] ?? '1') === '1',
            'password_require_symbols' => ($stored['password_require_symbols'] ?? '1') === '1',
            'passkeys' => ($stored['passkeys'] ?? '0') === '1',
            'passkeys_supported' => PasskeySupport::supported(),
        ];
    }

    /** Use the kit example only when defaulting a missing sender. */
    public static function mailFromAddress(?string $address): string
    {
        return match ($address) {
            null, '', 'hello@example.com' => 'no-reply@example.com',
            default => $address,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function mail(): array
    {
        $stored = Setting::getGroup('mail');
        $password = $stored['password'] ?? config('mail.mailers.smtp.password');

        return [
            'mailer' => $stored['mailer'] ?? config('mail.default'),
            'host' => $stored['host'] ?? config('mail.mailers.smtp.host'),
            'port' => (int) ($stored['port'] ?? config('mail.mailers.smtp.port')),
            'username' => $stored['username'] ?? config('mail.mailers.smtp.username'),
            // Never expose the password; only tell the UI whether one exists.
            'password' => null,
            'password_is_set' => $this->isFilled($password),
            'encryption' => $stored['encryption'] ?? config('mail.mailers.smtp.encryption'),
            'from_address' => $stored['from_address'] ?? self::mailFromAddress(config('mail.from.address')),
            'from_name' => $stored['from_name'] ?? config('mail.from.name'),
            'reply_to' => $stored['reply_to'] ?? config('mail.reply_to.address'),
            // 0 = unlimited; the outgoing-mail throttle treats <= 0 as "no cap".
            'send_limit' => (int) ($stored['send_limit'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function storage(): array
    {
        $stored = Setting::getGroup('storage');
        $spacesSecret = $stored['spaces_secret'] ?? config('filesystems.disks.do.secret');
        $awsSecret = $stored['aws_secret'] ?? config('filesystems.disks.s3.secret');
        $hetznerSecret = $stored['hetzner_secret'] ?? config('filesystems.disks.hetzner.secret');
        $r2Secret = $stored['r2_secret'] ?? config('filesystems.disks.r2.secret');

        return [
            'media_disk' => $stored['media_disk'] ?? config('media-library.disk_name'),
            'spaces_key' => $stored['spaces_key'] ?? config('filesystems.disks.do.key'),
            // Never expose S3/Spaces/Hetzner/R2 secrets; only tell the UI whether one exists.
            'spaces_secret' => null,
            'spaces_secret_is_set' => $this->isFilled($spacesSecret),
            'spaces_region' => $stored['spaces_region'] ?? config('filesystems.disks.do.region'),
            'spaces_bucket' => $stored['spaces_bucket'] ?? config('filesystems.disks.do.bucket'),
            'spaces_endpoint' => $stored['spaces_endpoint'] ?? config('filesystems.disks.do.endpoint'),
            'spaces_url' => $stored['spaces_url'] ?? config('filesystems.disks.do.url'),
            'aws_key' => $stored['aws_key'] ?? config('filesystems.disks.s3.key'),
            'aws_secret' => null,
            'aws_secret_is_set' => $this->isFilled($awsSecret),
            'aws_region' => $stored['aws_region'] ?? config('filesystems.disks.s3.region'),
            'aws_bucket' => $stored['aws_bucket'] ?? config('filesystems.disks.s3.bucket'),
            'aws_url' => $stored['aws_url'] ?? config('filesystems.disks.s3.url'),
            'aws_endpoint' => $stored['aws_endpoint'] ?? config('filesystems.disks.s3.endpoint'),
            'hetzner_key' => $stored['hetzner_key'] ?? config('filesystems.disks.hetzner.key'),
            'hetzner_secret' => null,
            'hetzner_secret_is_set' => $this->isFilled($hetznerSecret),
            'hetzner_region' => $stored['hetzner_region'] ?? config('filesystems.disks.hetzner.region'),
            'hetzner_bucket' => $stored['hetzner_bucket'] ?? config('filesystems.disks.hetzner.bucket'),
            'hetzner_endpoint' => $stored['hetzner_endpoint'] ?? config('filesystems.disks.hetzner.endpoint'),
            'hetzner_url' => $stored['hetzner_url'] ?? config('filesystems.disks.hetzner.url'),
            'r2_key' => $stored['r2_key'] ?? config('filesystems.disks.r2.key'),
            'r2_secret' => null,
            'r2_secret_is_set' => $this->isFilled($r2Secret),
            'r2_bucket' => $stored['r2_bucket'] ?? config('filesystems.disks.r2.bucket'),
            'r2_endpoint' => $stored['r2_endpoint'] ?? config('filesystems.disks.r2.endpoint'),
            'r2_url' => $stored['r2_url'] ?? config('filesystems.disks.r2.url'),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function storageUsage(): array
    {
        return [
            'used_bytes' => $this->computeStorageUsed(),
            'quota_bytes' => $this->storageQuotaBytes(),
        ];
    }

    private function isFilled(mixed $value): bool
    {
        return is_string($value) ? $value !== '' : $value !== null;
    }

    /**
     * Resolve a public-disk asset URL, guarding against mixed-content.
     *
     * The public disk builds its URL from APP_URL / the disk `url` config. When
     * that base is `http://` but the page is served over HTTPS, the browser
     * blocks the asset as mixed content, so `http://` URLs are rewritten to
     * protocol-relative `//…` and inherit the page scheme. An `https://` URL is
     * kept as-is: an https asset is never mixed content on any page, while
     * stripping its scheme would let an http page downgrade the request.
     * Relative/path-only URLs pass through.
     */
    private function publicUrl(string $path): string
    {
        $url = Storage::disk('public')->url($path);

        if (str_starts_with($url, 'http://')) {
            return substr($url, 5);   // 'http://...' → '//...'
        }

        return $url;
    }
}
