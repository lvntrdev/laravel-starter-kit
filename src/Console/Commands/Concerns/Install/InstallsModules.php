<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Composer\Autoload\ClassLoader;
use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Lvntr\StarterKit\Console\Support\RecipeRegistry;
use Lvntr\StarterKit\StarterKitServiceProvider;

use function Laravel\Prompts\multiselect;

/**
 * Default domain eject (User + Role), optional recipe packages and the Composer autoloader.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait InstallsModules
{
    /**
     * Whether the default domains (User + Role) should be ejected into
     * app/Domain on this run. True only on the first install when the opt-out
     * --without-eject flag is absent. Re-installs ($isFirstInstall === false)
     * and explicit opt-out both return false so the consumer's already-owned
     * app/Domain is never touched.
     *
     * Pure decision logic — no filesystem or eject side effects — so it is unit
     * testable in isolation (mirrors the env/gitignore merge helpers).
     */
    private function shouldEjectDefaultDomains(bool $isFirstInstall): bool
    {
        return $isFirstInstall && ! $this->option('without-eject');
    }

    /**
     * Eject each default domain into app/Domain by delegating to sk:eject.
     *
     * Each call passes:
     *   - --no-vue: the domain's Vue pages were already copied by the stub
     *     publish step, so eject only relocates the vendor backend runtime.
     *   - --skip-autoload: the installer runs ONE composer dump-autoload (step 6)
     *     after this, covering all ejected copies — a per-domain dump would be
     *     wasted work.
     *   - --force: REQUIRED here, and NOT a clobber risk. The stub publish step
     *     (step 1) runs BEFORE this one and ships
     *     stubs/app/Domain/{User,Role}/BulkActions/*, so by the time eject runs
     *     the app/Domain/{Name} directory already exists. sk:eject's
     *     directory-level idempotency guard (EjectCommand::handle():
     *     `! $force && isDirectory(app/Domain/{Name})`) would otherwise fire and
     *     make the eject a SILENT no-op — it warns, but callSilently swallows the
     *     warning, so nothing is copied yet the install would still report the
     *     domain as consumer-owned. --force tells eject to proceed. This is safe
     *     because the vendor source (src/Domain/{Name}) ships only
     *     Actions/DTOs/Events/Listeners/Queries and NO BulkActions: a forced eject
     *     can never overwrite the stub-published BulkActions files — the two file
     *     sets do not overlap.
     *
     * Why the old "never forward --force" assumption was wrong: it treated
     * app/Domain as purely the consumer's own code, but missed that the stub
     * publish step itself creates app/Domain/{Name} (BulkActions only) on a fresh
     * install — so the un-forced eject always no-op'd. The new contract is:
     * pre-existing-runtime gate + --force + post-eject evidence check (below).
     *
     * Pre-existing-runtime gate (the genuine consumer-code protection): BEFORE
     * ejecting, if app/Domain/{Name}/Actions already exists, real runtime — a
     * prior eject or hand-authored code — is present, so the domain is skipped
     * entirely (no --force over it, not added to the owned list). The
     * stub-published BulkActions-only directory has no Actions/ subdir, so a
     * genuinely fresh install passes the gate; real runtime does not.
     *
     * A non-SUCCESS eject only warns (does not abort the install). Because the
     * guard can no longer no-op the eject, SUCCESS is ALSO re-checked against the
     * filesystem: the domain is recorded as ejected only when its runtime
     * (app/Domain/{Name}/Actions) actually materialized — a skipped/no-op eject
     * must never be reported as "ejected". After a verified eject the App-FQCN
     * Event::listen injection is checked against DomainServiceProvider; a silent
     * injection failure (callSilently swallows the eject's own warning) would
     * break the audit log, so it is surfaced here.
     */
    private function ejectDefaultDomains(): void
    {
        foreach (self::DEFAULT_EJECT_DOMAINS as $domain) {
            // Pre-existing-runtime gate: a populated app/Domain/{Name}/Actions
            // means real runtime (a prior eject or hand-written code) is already
            // there — never --force over it; treat the domain as already owned and
            // move on. The stub-published BulkActions-only directory has no
            // Actions/ subdir, so a genuinely fresh install passes this gate.
            if ($this->domainHasRuntime($domain)) {
                $this->components->warn(
                    "app/Domain/{$domain} already contains runtime code — eject skipped to avoid overwriting it. "
                    .'On a fresh install this is unexpected; otherwise the domain is already owned by your app.'
                );

                continue;
            }

            $exitCode = $this->callSilently('sk:eject', [
                'domain' => $domain,
                '--no-vue' => true,
                '--skip-autoload' => true,
                // See the --force rationale in the method docblock: required so the
                // stub-published BulkActions-only directory does not trip eject's
                // idempotency guard; cannot clobber (vendor ships no BulkActions).
                '--force' => true,
            ]);

            if ($exitCode !== self::SUCCESS) {
                $this->components->warn(
                    "Eject for {$domain} returned a non-success status — it may not be fully owned by app/Domain. "
                    ."Re-run `php artisan sk:eject {$domain} --no-vue --force` after install to retry."
                );

                continue;
            }

            // Runtime-evidence check: SUCCESS alone is not proof the runtime was
            // copied. Record ownership only when app/Domain/{Name}/Actions truly
            // exists now — never let a no-op masquerade as a completed eject.
            if (! $this->domainHasRuntime($domain)) {
                $this->components->warn(
                    "Eject for {$domain} reported success but app/Domain/{$domain}/Actions was not created — "
                    ."the domain still runs from vendor. Re-run `php artisan sk:eject {$domain} --no-vue --force` to retry."
                );

                continue;
            }

            $this->ejectedDomains[] = $domain;

            $this->verifyEventBindingsInjected($domain);
        }
    }

    /**
     * Whether app/Domain/{Name} already holds real ejected/hand-authored runtime,
     * detected by the presence of its Actions/ subdirectory.
     *
     * Actions/ is the discriminator on purpose: every ejectable domain's vendor
     * source ships an Actions/ folder, whereas the stub publish step seeds only
     * app/Domain/{Name}/BulkActions/* (no Actions/). So this returns false for a
     * freshly stub-published BulkActions-only directory (the eject should proceed)
     * and true once genuine runtime has landed — which is exactly what both the
     * pre-eject gate and the post-eject evidence check need.
     *
     * Pure filesystem probe (no eject side effects) so it is unit testable in
     * isolation, mirroring shouldEjectDefaultDomains().
     */
    private function domainHasRuntime(string $domain): bool
    {
        return $this->files->isDirectory(base_path("app/Domain/{$domain}/Actions"));
    }

    /**
     * Lightweight audit-chain check: confirm the App-FQCN Event::listen bindings
     * the eject was supposed to inject are actually present in
     * app/Providers/DomainServiceProvider.php. callSilently() swallows sk:eject's
     * own warning if injection failed, so without this check a broken audit log
     * would pass install silently. A missing binding only warns (does not abort).
     */
    private function verifyEventBindingsInjected(string $domain): void
    {
        $providerPath = base_path('app/Providers/DomainServiceProvider.php');

        if (! $this->files->exists($providerPath)) {
            $this->components->warn(
                "DomainServiceProvider not found after ejecting {$domain} — audit-log event bindings could not be verified."
            );

            return;
        }

        $code = $this->files->get($providerPath);

        // Marker FQCN per domain; presence implies the eject's boot()-injection ran.
        $marker = match ($domain) {
            'User' => 'App\\Domain\\User\\Events\\UserCreated',
            'Role' => 'App\\Domain\\Role\\Events\\RoleCreated',
            default => null,
        };

        if ($marker === null) {
            return;
        }

        if (! str_contains($code, $marker)) {
            $this->components->warn(
                "Event bindings for {$domain} were not found in DomainServiceProvider — the audit log may not fire for "
                ."{$domain} actions. Add the App\\Domain\\{$domain} Event::listen lines manually, or re-run "
                ."`php artisan sk:eject {$domain} --no-vue --force`."
            );
        }
    }

    /**
     * Locate the composer executable. Falls back to `php composer.phar` or `composer`
     * when a direct binary cannot be resolved from PATH.
     *
     * @return list<string>
     */
    private function findComposerBinary(): array
    {
        if ($this->files->exists(base_path('composer.phar'))) {
            return [PHP_BINARY, base_path('composer.phar')];
        }

        return ['composer'];
    }

    /**
     * The recipe keys this run should install: whatever `--modules=` named, or
     * an interactive selection when the flag was omitted.
     *
     * @return list<string>
     */
    private function selectedRecipes(): array
    {
        $fromOption = $this->recipeKeysFromOption();

        return $fromOption !== [] ? $fromOption : $this->promptForRecipes();
    }

    /**
     * Normalized `--modules=` values. Accepts both repeated flags
     * (`--modules=telescope --modules=pulse`) and the comma-separated spelling
     * (`--modules=telescope,pulse`) the docs advertise, because an array option
     * hands the latter over as ONE untouched "telescope,pulse" string.
     *
     * Pure — no registry lookup, so an unknown key survives to be reported by
     * unknownRecipeKeys() rather than throwing here.
     *
     * @return list<string>
     */
    private function recipeKeysFromOption(): array
    {
        $keys = [];

        /** @var list<string> $values */
        $values = (array) $this->option('modules');

        foreach ($values as $value) {
            foreach (explode(',', $value) as $key) {
                $key = strtolower(trim($key));

                if ($key !== '') {
                    $keys[] = $key;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * `--modules=` values that name no known recipe. Pure decision, unit
     * testable in isolation; the caller fails the run on a non-empty result.
     *
     * @return list<string>
     */
    private function unknownRecipeKeys(): array
    {
        return array_values(array_diff(
            $this->recipeKeysFromOption(),
            array_keys(RecipeRegistry::all()),
        ));
    }

    /**
     * Ask which optional modules to install. Selecting none is a valid answer
     * (`required: false`), so the prompt never traps an operator who only wanted
     * the base kit.
     *
     * Returns [] without prompting when there is nobody to ask: a
     * non-interactive input (Symfony flips that for --no-interaction / -n before
     * the command runs) or no TTY on stdin (CI). The TTY test mirrors Laravel's
     * own configurePrompts() — relying on laravel/prompts to fall back to the
     * default would make an unattended install depend on library internals, and
     * the version pinned here has no Prompt::fake().
     *
     * @return list<string>
     */
    private function promptForRecipes(): array
    {
        if (! $this->input->isInteractive() || ! defined('STDIN') || ! stream_isatty(STDIN)) {
            return [];
        }

        $selected = multiselect(
            label: 'Install optional monitoring/debugging modules?',
            options: RecipeRegistry::labels(),
            required: false,
            hint: 'Select none to skip — any of these can be added later by hand.',
        );

        // multiselect() hands back the option KEYS, typed loosely as
        // array<int|string, int|string>; the recipe keys they carry are strings.
        return array_values(array_map(strval(...), $selected));
    }

    /**
     * `composer require` each selected recipe, then run its post-install
     * commands in order. Every recipe is attempted even when an earlier one
     * failed: they are independent, and stopping at the first failure would
     * silently drop modules the operator explicitly asked for.
     *
     * @param  list<string>  $keys
     * @return bool Whether every recipe installed cleanly.
     */
    private function installRecipes(array $keys): bool
    {
        $composer = $this->findComposerBinary();
        $failures = [];

        foreach ($keys as $key) {
            $recipe = RecipeRegistry::get($key);

            if (! $this->runProcessStep($this->recipeRequireCommand($composer, $recipe), timeout: 180)) {
                $failures[] = $key.' — '.($this->stepFailureDetail ?? '`composer require` failed.');

                continue;
            }

            // Already published by an earlier run: publishing again would put a
            // second, re-dated copy of the migration next to the first, and the
            // migrate step would die on "table already exists".
            if ($this->recipeMigrationsPublished($recipe['migrations']) || $this->recipeAlreadyWired($recipe['installed_when'])) {
                $this->installedRecipes[] = $key;

                continue;
            }

            $this->copyRecipeFiles($recipe['files']);

            foreach ($recipe['post_install'] as $artisanCommand) {
                if ($this->runProcessStep($this->recipeArtisanCommand($artisanCommand), timeout: 120)) {
                    continue;
                }

                $failures[] = sprintf(
                    '%s — the package was installed, but `php artisan %s` failed; run it by hand. %s',
                    $key,
                    $artisanCommand,
                    $this->stepFailureDetail ?? '',
                );

                // The package is on disk but not wired, so it must not be
                // reported as installed. Its remaining post-install commands
                // would only fail on the same cause.
                continue 2;
            }

            $this->addRecipeNpmDevDependencies($recipe['npm_dev']);

            if ($key === 'reverb') {
                $this->connectNotificationsToEcho();
            }

            $this->installedRecipes[] = $key;
        }

        if ($failures !== []) {
            $this->stepFailureDetail = implode(PHP_EOL.'  ', $failures);

            return false;
        }

        $this->stepFailureDetail = null;

        return true;
    }

    /**
     * Whether database/migrations already holds one of these migrations, under
     * any date prefix.
     *
     * @param  list<string>  $basenames
     */
    private function recipeMigrationsPublished(array $basenames): bool
    {
        foreach ($basenames as $basename) {
            if (glob(database_path("migrations/*_{$basename}.php"))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any of the recipe's marker paths exists — its post-install
     * already ran on this app.
     *
     * @param  list<string>  $paths
     */
    private function recipeAlreadyWired(array $paths): bool
    {
        foreach ($paths as $path) {
            if (file_exists(base_path($path))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copy a recipe's kit-provided files into the app, never over an
     * existing file.
     *
     * @param  array<string, string>  $files  app path => package-relative source
     */
    private function copyRecipeFiles(array $files): void
    {
        foreach ($files as $target => $source) {
            $targetPath = base_path($target);

            if (file_exists($targetPath)) {
                continue;
            }

            if (! is_dir(dirname($targetPath))) {
                mkdir(dirname($targetPath), 0755, true);
            }

            copy(StarterKitServiceProvider::basePath($source), $targetPath);
        }
    }

    /**
     * Add a recipe's front-end packages to package.json devDependencies,
     * keeping any version the app already lists (in either dependency map).
     *
     * @param  array<string, string>  $packages
     */
    private function addRecipeNpmDevDependencies(array $packages): void
    {
        $path = base_path('package.json');

        if ($packages === [] || ! is_file($path)) {
            return;
        }

        $json = json_decode((string) file_get_contents($path), true);

        if (! is_array($json)) {
            return;
        }

        $missing = array_diff_key($packages, $json['dependencies'] ?? [], $json['devDependencies'] ?? []);

        if ($missing === []) {
            return;
        }

        $json['devDependencies'] = array_merge($json['devDependencies'] ?? [], $missing);

        file_put_contents(
            $path,
            json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );
    }

    /**
     * Connect the notification bell to the Echo setup install:broadcasting
     * wrote into app.ts. An app.ts of another shape is left alone: the bell
     * then keeps refreshing on page load and focus.
     */
    private function connectNotificationsToEcho(): void
    {
        $path = resource_path('js/app.ts');
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        if (str_contains($contents, 'connectNotifications')) {
            return;
        }

        $connected = preg_replace(
            '/^import \{ configureEcho \} from (\S+);$(.*?^configureEcho\(\{.*?^\}\);$)/ms',
            "import { configureEcho, echo } from $1;\n"
                ."import { connectNotifications } from '@/composables/useNotifications';$2\n\n"
                .'connectNotifications(() => echo());',
            $contents,
            limit: 1,
            count: $replaced,
        );

        if ($connected !== null && $replaced === 1) {
            file_put_contents($path, $connected);

            return;
        }

        $this->components->warn('Live notifications were not connected: add connectNotifications(() => echo()) to resources/js/app.ts (see docs/notifications.md).');
    }

    /**
     * The composer invocation for one recipe. Pure — built here rather than
     * inline so it can be asserted without a network call.
     *
     * @param  list<string>  $composer
     * @param  array{composer: string, dev: bool, label: string, post_install: list<string>, migrations: list<string>, npm_dev: array<string, string>, files: array<string, string>, installed_when: list<string>}  $recipe
     * @return list<string>
     */
    private function recipeRequireCommand(array $composer, array $recipe): array
    {
        return array_values(array_filter([
            ...$composer,
            'require',
            $recipe['dev'] ? '--dev' : null,
            $recipe['composer'],
            '--no-interaction',
        ], fn (?string $part): bool => $part !== null));
    }

    /**
     * A recipe's post-install Artisan command, as a CHILD php process.
     *
     * Not Artisan::call(): the package was installed seconds ago by the composer
     * run above, so its service provider was never registered in THIS
     * already-booted process and `telescope:install` does not exist here —
     * an in-process call would always die with "command not found". A fresh
     * process boots after composer's package discovery and finds it. Same shape
     * as the wayfinder:generate step further down.
     *
     * --no-interaction is appended so an unattended install can never stall on a
     * third-party package's prompt. Splitting on whitespace is safe because the
     * strings come from RecipeRegistry's own constant, never from user input.
     *
     * @return list<string>
     */
    private function recipeArtisanCommand(string $command): array
    {
        $tokens = preg_split('/\s+/', trim($command)) ?: [];

        return [PHP_BINARY, base_path('artisan'), ...$tokens, '--no-interaction'];
    }

    /**
     * Re-register Composer's autoloader in the current process so that classes
     * published during this install (e.g. app/Enums/RoleEnum.php) can be resolved
     * by the seeders that run later in the same PHP request.
     */
    private function refreshAutoloader(): void
    {
        $autoloadPath = base_path('vendor/autoload.php');

        if (! $this->files->exists($autoloadPath)) {
            return;
        }

        // Clear any opcache entries for the regenerated composer autoload files.
        if (function_exists('opcache_invalidate')) {
            foreach (['autoload_classmap.php', 'autoload_psr4.php', 'autoload_static.php', 'autoload_real.php'] as $file) {
                $path = base_path('vendor/composer/'.$file);
                if ($this->files->exists($path)) {
                    @opcache_invalidate($path, true);
                }
            }
        }

        // Re-include the freshly generated classmap/psr4 maps into the active ClassLoader
        // instance so newly published files become discoverable immediately.
        $loaders = ClassLoader::getRegisteredLoaders();
        foreach ($loaders as $vendorDir => $loader) {
            $classMap = $vendorDir.'/composer/autoload_classmap.php';
            if (file_exists($classMap)) {
                $map = require $classMap;
                if (is_array($map)) {
                    $loader->addClassMap($map);
                }
            }
        }
    }
}
