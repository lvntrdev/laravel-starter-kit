<?php

namespace App\Http\Middleware;

use App\Domain\Setting\Queries\SettingsDefaultsQuery;
use App\Models\ContentLanguage;
use App\Models\Setting;
use Composer\InstalledVersions;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Middleware;
use Laravel\Fortify\Features;
use Lvntr\StarterKit\Support\ThemeResolver;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Installer routes: minimal shared data (no DB queries)
        if ($request->is('install*')) {
            return [
                ...parent::share($request),
                'appName' => config('app.name'),
                'timezone' => config('app.display_timezone'),
                'locale' => app()->getLocale(),
                'availableLocales' => config('app.languages', []),
                // No DB on the installer: hand the boot a static appearance
                // default so the install screen still applies a coherent theme.
                'appearance' => $this->installerAppearanceDefaults(),
                'flash' => [
                    'success' => $request->session()->get('success'),
                    'error' => $request->session()->get('error'),
                ],
            ];
        }

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'timezone' => resolve_display_timezone($request->user()),
            'appLogo' => fn () => ($logo = Setting::getValue('general.logo')) ? Storage::disk('public')->url($logo) : null,
            // Global appearance defaults (theme/accent/dark/sidebar + logo &
            // favicon URLs) shared to EVERY page — including the login screen —
            // so boot can apply the admin-set look for logged-out / not-yet-
            // personalized users. Resolved lazily so it costs nothing on
            // partial reloads that don't request it. Only non-sensitive,
            // already-public values are exposed here: `available_themes` (the
            // installed theme-folder enumeration) and `runtime_themes` (the
            // runtime-vs-build badge source) are stripped — both are only needed
            // by the permission-gated Görünüm tab, which reads them from the
            // settings index payload, not from this unauthenticated share.
            'appearance' => fn () => Arr::except(app(SettingsDefaultsQuery::class)->appearance(), ['available_themes', 'runtime_themes']),
            'appVersion' => InstalledVersions::getPrettyVersion('lvntr/laravel-starter-kit'),
            // Only share env/debug signals in non-production environments —
            // exposing them to every authenticated user in prod leaks useful
            // fingerprinting info (and advertises that APP_DEBUG is on).
            'appEnv' => fn () => app()->environment('production') ? null : config('app.env'),
            // `appDebug` is the exception: the header's "Debug Mode" badge is the
            // only thing that catches an APP_DEBUG=true left on in production, so
            // hiding it there removes the warning exactly where it matters most.
            // Gate on the audience instead of the environment — system_admin sees
            // it in every environment, nobody else ever does. The `roles` relation
            // is already loaded for the `auth` share below, so this costs no query.
            'appDebug' => fn () => (bool) config('app.debug')
                && ($request->user()?->hasRole('system_admin') ?? false),
            'locale' => app()->getLocale(),
            'availableLocales' => config('app.languages', []),
            // Content languages are a separate concept from the admin UI locale:
            // they drive multilingual *content* fields (TranslatableInput), not the
            // interface translation. Shared lazily so it's only resolved on demand.
            //
            // Falls back to the configured UI languages on a fresh install /
            // pre-migrate request (the table may not exist yet) instead of
            // throwing. Cached ~1h; the ContentLanguage model flushes the cache
            // on every save/delete, so CRUD reflects immediately.
            'availableContentLocales' => fn () => $this->availableContentLocales(),
            'auth' => [
                // `timezone` needs no explicit entry: it is fillable and not
                // in the model's $hidden, so the model's own serialization
                // already carries it. Flattening to toArray() here would add
                // no field and only trade the model for an array.
                'user' => $request->user()?->loadMissing('media'),
                'role' => (function () use ($request) {
                    $role = $request->user()?->roles->first();
                    if (! $role) {
                        return null;
                    }

                    $locale = app()->getLocale();

                    // 1. DB-stored display_name for the current locale
                    if (is_array($role->display_name) && ! empty($role->display_name[$locale])) {
                        return $role->display_name[$locale];
                    }

                    // 2. Config-driven localized name (no DB dependency)
                    $fromConfig = config("permission-resources.display_names.roles.{$role->name}.{$locale}");
                    if (is_string($fromConfig) && $fromConfig !== '') {
                        return $fromConfig;
                    }

                    // 3. Prettify the slug (e.g. "system_admin" → "System Admin")
                    return Str::headline((string) $role->name);
                })(),
                'role_names' => $request->user()?->roles->pluck('name')->values() ?? [],
                'permissions' => $request->user()?->getAllPermissions()->pluck('name')->values() ?? [],
            ],
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
                'info' => $request->session()->get('info'),
                'status' => $request->session()->get('status'),
            ],
            'features' => [
                'registration' => Features::enabled(Features::registration()),
                'email_verification' => Features::enabled(Features::emailVerification()),
                'two_factor' => Features::enabled(Features::twoFactorAuthentication()),
                'password_reset' => Features::enabled(Features::resetPasswords()),
                'passkeys' => Features::enabled(Features::passkeys()),
            ],
            'turnstile' => [
                'enabled' => (bool) config('services.turnstile.enabled'),
                'site_key' => config('services.turnstile.enabled') ? config('services.turnstile.site_key') : null,
            ],
        ];
    }

    /**
     * Static appearance defaults for the installer (no DB available).
     *
     * Mirrors the shape of the globally shared appearance prop (the
     * SettingsDefaultsQuery::appearance() payload minus `available_themes`,
     * which is reserved for the permission-gated settings page) with neutral
     * defaults and no logo/favicon URLs, so the install screen's boot logic can
     * read the same prop shape it sees everywhere else.
     *
     * @return array<string, mixed>
     */
    protected function installerAppearanceDefaults(): array
    {
        return [
            'theme' => ThemeResolver::activeTheme(),
            'accent_color' => 'default',
            'dark_mode_default' => false,
            'sidebar_style' => 'colored',
            'logo_light_url' => null,
            'logo_dark_url' => null,
            'favicon_url' => null,
        ];
    }

    /**
     * Active content languages as a { code: name } map for translatable fields.
     *
     * Falls back to the configured admin UI languages when the table is absent
     * (fresh install / pre-migrate) or empty, so multilingual forms never break.
     *
     * @return array<string, string>
     */
    protected function availableContentLocales(): array
    {
        $fallback = config('app.languages', []);

        // On a cache hit the closure never runs — no per-request schema probe
        // and no DB round-trip. The QueryException catch covers the pre-migrate
        // case (table absent) without the cost of Schema::hasTable every request.
        try {
            $locales = Cache::remember(ContentLanguage::AVAILABLE_CACHE_KEY, 3600, function () {
                return ContentLanguage::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('code')
                    ->pluck('name', 'code')
                    ->all();
            });
        } catch (QueryException) {
            return $fallback;
        }

        return empty($locales) ? $fallback : $locales;
    }
}
