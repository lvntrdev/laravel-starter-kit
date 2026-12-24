<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Console\Support;

use InvalidArgumentException;
use Lvntr\StarterKit\Console\Commands\PublishCommand;

/**
 * Static catalog of optional package recipes offered by
 * `sk:install` (and, later, `sk:publish`/`sk:doctor`). Mirrors the shape of
 * {@see PublishCommand::PUBLISHABLE_TAGS}:
 * a single source-of-truth array read by whichever command needs it.
 *
 * This class is intentionally side-effect-free — it only returns data. Running
 * `composer require` / `artisan` for a selected recipe is the caller's job
 * (`InstallCommand`), not this registry's.
 */
class RecipeRegistry
{
    /**
     * `migrations` lists the basenames (no date prefix) of the migrations a
     * recipe's `post_install` publishes into database/migrations. Laravel's
     * vendor:publish re-dates a published migration to "now", so a second run
     * cannot see the first copy; the installer uses these names to skip a
     * recipe that is already published.
     *
     * `npm_dev` (name => constraint) is added to package.json devDependencies
     * after the post-install commands succeed — only names the app does not
     * already list. Nothing is installed here; the next `npm install` does it.
     *
     * `files` (app path => package-relative source) are copied before the
     * post-install commands, only when the app path does not exist yet.
     * `installed_when` lists app paths whose presence means the recipe's
     * post-install already ran (same skip as `migrations`).
     *
     * @var array<string, array{composer: string, dev: bool, label: string, post_install: list<string>, migrations: list<string>, npm_dev: array<string, string>, files: array<string, string>, installed_when: list<string>}>
     */
    private const RECIPES = [
        // NOT a --dev requirement, deliberately: `telescope:install` registers
        // App\Providers\TelescopeServiceProvider (which extends Telescope's own
        // provider) in bootstrap/providers.php, so a production deploy running
        // `composer install --no-dev` would boot into a missing parent class and
        // fail to start. Telescope's generated provider already filters recording
        // down to exceptions/failed jobs outside local, which is what keeps it
        // cheap in production. A local-only install is still possible by hand:
        // https://laravel.com/docs/13.x/telescope#local-only-installation
        'telescope' => [
            'composer' => 'laravel/telescope',
            'dev' => false,
            'label' => 'Laravel Telescope (debugging/request inspector)',
            'post_install' => ['telescope:install'],
            'migrations' => ['create_telescope_entries_table'],
            'npm_dev' => [],
            'files' => [],
            'installed_when' => [],
        ],
        // Pulse registers its migrations as PUBLISHABLE, not as an auto-loaded
        // migration path, so the installer's later `migrate` creates no Pulse
        // table unless they are published first.
        'pulse' => [
            'composer' => 'laravel/pulse',
            'dev' => false,
            'label' => 'Laravel Pulse (application performance monitoring)',
            'post_install' => ['vendor:publish --tag=pulse-migrations'],
            'migrations' => ['create_pulse_tables'],
            'npm_dev' => [],
            'files' => [],
            'installed_when' => [],
        ],
        'horizon' => [
            'composer' => 'laravel/horizon',
            'dev' => false,
            'label' => 'Laravel Horizon (Redis queue dashboard/supervisor)',
            'post_install' => ['horizon:install'],
            'migrations' => [],
            'npm_dev' => [],
            'files' => [],
            'installed_when' => [],
        ],
        'sentry' => [
            'composer' => 'sentry/sentry-laravel',
            'dev' => false,
            'label' => 'Sentry (error tracking)',
            'post_install' => ['vendor:publish --tag=sentry-config'],
            'migrations' => [],
            'npm_dev' => [],
            'files' => [],
            'installed_when' => [],
        ],
        // `install:broadcasting` runs non-interactively here: `--reverb` answers
        // the driver select, `--without-node` skips its npm install/build (that
        // step forces TTY mode and throws in a non-TTY child process). It does
        // NOT run `reverb:install` — it skips that whenever laravel/reverb is
        // already installed, which the recipe's `composer require` guarantees —
        // so the REVERB_* env keys and config/reverb.php come from the second
        // step. Order matters: once routes/channels.php exists, `reverb:install`
        // no longer re-enters `install:broadcasting` without these flags.
        // No `--force`: it would overwrite an existing routes/channels.php.
        // Note: with `vue` in package.json, `install:broadcasting` also inserts
        // a `configureEcho` import from @laravel/echo-vue into resources/js/app.ts.
        // `--without-node` skipped the npm side, so `npm_dev` adds the Echo
        // packages to package.json devDependencies; the installer's own
        // `npm install` step (or the user's) then installs them before the build.
        'reverb' => [
            'composer' => 'laravel/reverb',
            'dev' => false,
            'label' => 'Laravel Reverb (WebSocket server for broadcasting)',
            'post_install' => ['install:broadcasting --reverb --without-node', 'reverb:install'],
            'migrations' => [],
            'npm_dev' => ['laravel-echo' => '^2.6', 'pusher-js' => '^8.4', '@laravel/echo-vue' => '^2.6'],
            // UUID-safe channel callback, written only when the app has no
            // routes/channels.php yet; install:broadcasting then keeps it.
            'files' => ['routes/channels.php' => 'resources/recipes/reverb/channels.php'],
            // reverb:install's config — present means the post-install already
            // ran. install:broadcasting re-patches app.ts with a second
            // configureEcho block on every run, so a re-run must not repeat it.
            'installed_when' => ['config/reverb.php'],
        ],
        // Spatie's provider is a laravel-package-tools provider named
        // `laravel-backup`, so its config publishes under `backup-config`.
        // A `--provider="..."` form is avoided on purpose: post_install is split
        // on whitespace and run without a shell, so the quotes would reach
        // artisan literally and match nothing.
        'backup' => [
            'composer' => 'spatie/laravel-backup',
            'dev' => false,
            'label' => 'Spatie Laravel Backup (application + database backups)',
            'post_install' => ['vendor:publish --tag=backup-config'],
            'migrations' => [],
            'npm_dev' => [],
            'files' => [],
            'installed_when' => [],
        ],
        // Nothing to run after the install: the kit ships the table and the
        // settings screen, and the keys are entered in the panel.
        'socialite' => [
            'composer' => 'laravel/socialite',
            'dev' => false,
            'label' => 'Laravel Socialite (sign in with Google, GitHub or Microsoft)',
            'post_install' => [],
            'migrations' => [],
            'npm_dev' => [],
            'files' => [],
            'installed_when' => [],
        ],
    ];

    /**
     * @return array<string, array{composer: string, dev: bool, label: string, post_install: list<string>, migrations: list<string>, npm_dev: array<string, string>, files: array<string, string>, installed_when: list<string>}>
     */
    public static function all(): array
    {
        return self::RECIPES;
    }

    /**
     * @return array{composer: string, dev: bool, label: string, post_install: list<string>, migrations: list<string>, npm_dev: array<string, string>, files: array<string, string>, installed_when: list<string>}
     */
    public static function get(string $key): array
    {
        if (! isset(self::RECIPES[$key])) {
            throw new InvalidArgumentException("Unknown recipe: {$key}");
        }

        return self::RECIPES[$key];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return array_map(fn (array $recipe): string => $recipe['label'], self::RECIPES);
    }
}
