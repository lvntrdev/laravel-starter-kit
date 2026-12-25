<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Update;

use Lvntr\StarterKit\Console\Commands\UpdateCommand;
use Lvntr\StarterKit\StarterKitServiceProvider;

/**
 * One-time edits of files the application owns: config, package.json, helpers, stale imports.
 *
 * Part of {@see UpdateCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait MigratesApplicationFiles
{
    /**
     * Inject the kit's S3-compatible disks (DigitalOcean Spaces, Hetzner Object
     * Storage, Cloudflare R2) into config/filesystems.php when not already present.
     */
    private function injectFilesystemsConfig(): void
    {
        $configPath = config_path('filesystems.php');

        if (! $this->files->exists($configPath)) {
            return;
        }

        // disk name => env prefix
        foreach (['do' => 'DO_SPACES', 'hetzner' => 'HETZNER_S3', 'r2' => 'R2'] as $name => $env) {
            // R2 has no regions; the S3 client still needs one and R2 expects `auto`.
            $region = $name === 'r2' ? "env('{$env}_REGION', 'auto')" : "env('{$env}_REGION')";

            $content = $this->files->get($configPath);

            // Check if the disk is already inside the 'disks' section
            $disksPos = strpos($content, "'disks'");
            if ($disksPos === false) {
                return;
            }

            $disksClosingPos = strpos($content, "\n    ],", $disksPos);
            if ($disksClosingPos === false) {
                return;
            }

            $disksSection = substr($content, $disksPos, $disksClosingPos - $disksPos);
            if (str_contains($disksSection, "'{$name}'")) {
                continue;
            }

            $diskConfig = <<<PHP

        '{$name}' => [
            'driver' => 's3',
            'key' => env('{$env}_KEY'),
            'secret' => env('{$env}_SECRET'),
            'region' => {$region},
            'bucket' => env('{$env}_BUCKET'),
            'endpoint' => env('{$env}_ENDPOINT'),
            'url' => env('{$env}_URL'),
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ],
PHP;

            $content = substr_replace($content, $diskConfig."\n\n    ],", $disksClosingPos + 1, strlen('    ],'));

            $this->files->put($configPath, $content);

            $this->updated[] = "config/filesystems.php (injected '{$name}' disk)";
        }
    }

    /**
     * Inject the role_colors block into config/permission-resources.php if missing.
     * The config is user-modifiable (never overwritten on update), so new keys
     * added by the kit must be injected — same pattern as the DO Spaces disk.
     */
    private function injectRoleColorsConfig(): void
    {
        $configPath = config_path('permission-resources.php');

        if (! $this->files->exists($configPath)) {
            return;
        }

        $content = $this->files->get($configPath);

        if (str_contains($content, "'role_colors'")) {
            return;
        }

        // Anchor: insert right after the role_groups array closes.
        $groupsPos = strpos($content, "'role_groups'");
        if ($groupsPos === false) {
            return;
        }

        $closingPos = strpos($content, "\n    ],", $groupsPos);
        if ($closingPos === false) {
            return;
        }

        $block = <<<'PHP'

    /*
    |--------------------------------------------------------------------------
    | Role Colors
    |--------------------------------------------------------------------------
    |
    | Tag color for each default role — a Tailwind color name (indigo, emerald,
    | rose, …) or a PrimeVue severity. Seeded into the roles table and used by
    | the role tags in the admin UI.
    |
    */

    'role_colors' => [
        'system_admin' => 'rose',
        'admin' => 'indigo',
        'user' => 'slate',
    ],
PHP;

        $content = substr_replace($content, "\n    ],\n".$block, $closingPos, strlen("\n    ],"));

        $this->files->put($configPath, $content);

        $this->updated[] = 'config/permission-resources.php (injected role_colors)';
    }

    /**
     * One-time migration: when the legacy `app/helpers.php` exists, decide
     * whether it is safe to remove (matches a known stock hash) or whether
     * the user has customized it (warn and leave the file in place so their
     * code is not destroyed).
     */
    private function migrateLegacyHelpersFile(): void
    {
        $legacyPath = base_path('app/helpers.php');

        if (! $this->files->exists($legacyPath)) {
            return;
        }

        $hash = md5_file($legacyPath);

        if (in_array($hash, self::LEGACY_HELPERS_STOCK_HASHES, true)) {
            $this->files->delete($legacyPath);
            $this->removed[] = 'app/helpers.php';

            return;
        }

        $this->newLine();
        $this->components->warn('app/helpers.php contains custom code — left in place.');
        $this->line('  <fg=gray>Move your helpers to app/Helpers/custom.php and delete app/helpers.php manually.</>');
        $this->line('  <fg=gray>to_api() and format_date() are now provided by the package — drop them from your file.</>');
        $this->newLine();
    }

    /**
     * Merge the stub package.json into the application's package.json.
     *
     * Mirrors the strategy used at install time: stub version wins for shared
     * dependency versions, user-added dependencies (and any extra root-level
     * keys) are preserved. We only record an "updated" entry when the merge
     * actually changes the file on disk — re-running `sk:update` is otherwise
     * a no-op for users whose package.json is already in sync. A dry run
     * reports the same entry without writing.
     */
    private function mergePackageJson(bool $dryRun = false): void
    {
        $stubPath = StarterKitServiceProvider::stubsPath('package.json');
        $targetPath = base_path('package.json');

        if (! $this->files->exists($stubPath)) {
            return;
        }

        if (! $this->files->exists($targetPath)) {
            if (! $dryRun) {
                $this->files->copy($stubPath, $targetPath);
            }
            $this->added[] = 'package.json';

            return;
        }

        /** @var array<string, mixed>|null $stub */
        $stub = json_decode($this->files->get($stubPath), true);
        /** @var array<string, mixed>|null $current */
        $current = json_decode($this->files->get($targetPath), true);

        if (! is_array($stub) || ! is_array($current)) {
            // Malformed JSON — fall back to stub to guarantee a working build.
            if (! $dryRun) {
                $this->files->copy($stubPath, $targetPath);
            }
            $this->updated[] = 'package.json';

            return;
        }

        // Stub keys win at the root level; user-added extra keys are preserved.
        $merged = array_merge($current, $stub);

        // For dependency, override and script sections, union the two maps so user extras
        // survive while stub values override any shared key.
        foreach (['dependencies', 'devDependencies', 'overrides', 'scripts'] as $section) {
            $stubSection = $stub[$section] ?? [];
            $currentSection = $current[$section] ?? [];

            if (! is_array($stubSection) || ! is_array($currentSection)) {
                continue;
            }

            $isScripts = $section === 'scripts';

            // A MOVED constraint (not a newly added one) is what strands the
            // app's package-lock.json: the lock still pins the old graph, and
            // for a package family whose peers are pinned exactly — tiptap is
            // the standing example — npm cannot re-resolve it in place and
            // fails with ERESOLVE. printSummary() turns this flag into the
            // recovery command.
            foreach ($isScripts ? [] : $stubSection as $name => $version) {
                if (isset($currentSection[$name]) && $currentSection[$name] !== $version) {
                    $this->dependencyVersionsChanged = true;
                    break;
                }
            }

            $mergedSection = array_merge($currentSection, $stubSection);
            // Scripts keep the consumer's order; dependency maps are sorted like npm writes them.
            if (! $isScripts) {
                ksort($mergedSection);
            }
            $merged[$section] = $mergedSection;
        }

        $rendered = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        if ($rendered === $this->files->get($targetPath)) {
            return;
        }

        if (! $dryRun) {
            $this->files->put($targetPath, $rendered);
        }
        $this->updated[] = 'package.json (merged stub dependencies — run npm install)';
    }

    /**
     * Rewrite stale import specifiers (see STALE_IMPORT_REWRITES) in consumer
     * Vue/TS/JS files under resources/js. Touches only files that actually contain
     * a stale path, and only the specifier substring — user code is otherwise left
     * untouched. Idempotent: a file already on the vendor path is skipped.
     */
    private function migrateStaleImports(bool $dryRun): void
    {
        $root = base_path('resources/js');

        if (! $this->files->isDirectory($root)) {
            return;
        }

        foreach ($this->files->allFiles($root) as $file) {
            if (! in_array($file->getExtension(), ['vue', 'ts', 'js'], true)) {
                continue;
            }

            $path = $file->getPathname();
            $content = $this->files->get($path);
            $rewritten = $content;

            foreach (self::STALE_IMPORT_REWRITES as $old => $new) {
                if (str_contains($rewritten, $old)) {
                    $rewritten = str_replace($old, $new, $rewritten);
                }
            }

            if ($rewritten === $content) {
                continue;
            }

            if (! $dryRun) {
                $this->files->put($path, $rewritten);
            }

            $this->updated[] = str_replace(base_path().'/', '', $path).' (rewrote stale import path)';
        }
    }

    /**
     * Rewrite composer.json autoload `files` entry: legacy `app/helpers.php`
     * becomes `app/Helpers/custom.php`. The package now ships `to_api()` and
     * `format_date()` from vendor — the app file is purely user-owned.
     */
    private function rewriteHelpersAutoload(): void
    {
        $composerPath = base_path('composer.json');

        if (! $this->files->exists($composerPath)) {
            return;
        }

        $data = json_decode($this->files->get($composerPath), true);

        if (! is_array($data)) {
            return;
        }

        $files = $data['autoload']['files'] ?? [];
        $hasLegacyEntry = in_array('app/helpers.php', $files, true);
        $hasCustomEntry = in_array('app/Helpers/custom.php', $files, true);
        $legacyFileStillPresent = $this->files->exists(base_path('app/helpers.php'));

        // Only drop the legacy autoload entry when the file is gone too —
        // otherwise the user's custom code in app/helpers.php would silently
        // stop loading. migrateLegacyHelpersFile() handles deletion.
        $shouldDropLegacy = $hasLegacyEntry && ! $legacyFileStillPresent;
        $shouldAddCustom = ! $hasCustomEntry;

        if (! $shouldDropLegacy && ! $shouldAddCustom) {
            return;
        }

        if ($shouldDropLegacy) {
            $files = array_values(array_filter($files, fn ($entry) => $entry !== 'app/helpers.php'));
        }

        if ($shouldAddCustom) {
            $files[] = 'app/Helpers/custom.php';
        }

        $data['autoload']['files'] = array_values(array_unique($files));

        $this->files->put(
            $composerPath,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );

        $this->updated[] = 'composer.json (rewrote helpers autoload entry)';
    }
}
