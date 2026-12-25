<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Lvntr\StarterKit\Console\Commands\Concerns\ComparesPublishedStubs;
use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Lvntr\StarterKit\StarterKitServiceProvider;

/**
 * Copying the stub tree into the application, plus package.json and .gitignore merging.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait PublishesScaffolding
{
    /**
     * Recursively publish a directory.
     *
     * Not a plain copy loop. Everything outside $preservablePaths used to be
     * overwritten unconditionally, which made a second `sk:install` a silent
     * data-loss event: a consumer who edited a published controller got the
     * stub back with nothing in the summary saying their work was gone. The
     * hash registry already records what the kit SHIPPED for each path, so the
     * same three-way comparison `sk:update` uses ({@see ComparesPublishedStubs})
     * now guards this loop too — a file that differs from what we shipped is
     * the consumer's, and it is preserved and reported instead of clobbered.
     * On a re-install that extends to a path the registry has NO record of:
     * once the registry is authoritative, "never shipped here" is as good a
     * proof of consumer ownership as "shipped, then edited".
     * `--force` still takes the package version, as documented.
     */
    private function publishDirectory(string $source, string $destination, bool $force): void
    {
        if (! $this->files->isDirectory($source)) {
            return;
        }

        if (! $this->dryRun && ! $this->files->isDirectory($destination)) {
            $this->files->makeDirectory($destination, 0755, true);
        }

        // Read once. The old re-install guard re-read and re-decoded the whole
        // registry inside the loop, once per stub file.
        $registry = $this->loadHashRegistry();

        // Is the registry authoritative for this run? Only if the kit has
        // published into this application before — read from the same file, via
        // the same accessor, that decides first-install everywhere else, so the
        // two can never disagree.
        //
        // This is the fact the decision was missing. With an authoritative
        // registry, "no record for this path" stops being a shrug and becomes
        // evidence: the kit knows what it shipped here, so a path it has NO
        // record of is a path it has never shipped here — and the file sitting
        // at that path is therefore the consumer's own, not a stale copy of
        // ours. A newer package version that starts shipping into an occupied
        // path used to overwrite it silently.
        //
        // On a first install there is no registry to be authoritative with:
        // every path reads as untracked, and preserving them would leave a
        // fresh Laravel skeleton half-scaffolded while reporting success. That
        // direction keeps today's behaviour byte for byte, with the
        // detectExistingApp() stop above as its guard.
        $registryIsAuthoritative = ! $this->isFirstInstall();

        // A registry file that exists but decodes to nothing (truncated by a
        // killed run, corrupted, hand-edited) is authoritative and empty: every
        // single path then reads UNTRACKED and is preserved, so the run
        // publishes nothing and still reports success. Preserving is the right
        // direction — the alternative is overwriting consumer files on the
        // strength of a file we could not read — but silence is not: the
        // operator has to be told why nothing was published and how to get the
        // registry back.
        if ($registryIsAuthoritative && $registry === []) {
            $this->components->warn(
                'The published-file registry exists but is empty or unreadable, so every existing '
                .'target is being preserved and this run will publish almost nothing. Rebuild it with '
                .'`php artisan sk:install --adopt`, or force a republish with `php artisan sk:install --force` '
                .'(--force OVERWRITES files you have edited).'
            );
        }

        foreach ($this->files->allFiles($source, true) as $file) {
            $relativePath = $file->getRelativePathname();
            $normalizedPath = str_replace('\\', '/', $relativePath);

            // package.json is merged separately to preserve user-added dependencies.
            if ($normalizedPath === 'package.json') {
                continue;
            }

            // Dependencies, build output, generated type files, and OS junk are
            // regenerated locally and must never reach a consumer app. Guarded here
            // (independent of git / Composer export-ignore) so that path or working-copy
            // installs are protected too.
            if ($this->isIgnoredStubFile($normalizedPath)) {
                continue;
            }

            foreach ($this->getSkipPaths() as $skipPath) {
                if (str_starts_with($normalizedPath, $skipPath)) {
                    continue 2; // skip this file
                }
            }

            $targetPath = $destination.DIRECTORY_SEPARATOR.$relativePath;
            $targetDir = dirname($targetPath);

            if (! $this->dryRun && ! $this->files->isDirectory($targetDir)) {
                $this->files->makeDirectory($targetDir, 0755, true);
            }

            $targetExists = $this->files->exists($targetPath);

            if (! $force && $this->isPreservable($relativePath) && $targetExists) {
                $this->skipped[] = $relativePath;

                continue;
            }

            // Re-install guard: if hash registry exists and has a record for this file
            // but the target is missing, the user intentionally deleted it — don't restore.
            if (! $force && ! $targetExists && $this->registryRecordFor($registry, $normalizedPath) !== null) {
                $this->skipped[] = $relativePath;

                continue;
            }

            // Hash-aware overwrite guard. Only the outcomes that mean "do not
            // write" stop the copy:
            //   - OPTED_OUT   the consumer excluded this path at install time
            //   - UP_TO_DATE  we have shipped nothing new, so the difference on
            //                 disk is theirs
            //   - MODIFIED    a new version exists AND they edited their copy
            //   - UNTRACKED   only when the registry is authoritative (below)
            // IDENTICAL and WRITE fall through (an identical copy is a harmless
            // no-op write that keeps the published count honest).
            // md5_file() returns false for an unreadable path (and for a
            // directory sitting where a file should be). Falling back to null
            // keeps the pre-guard behaviour — publish — instead of raising a
            // TypeError on a tree we cannot read anyway.
            if ($targetExists) {
                $decision = $this->decidePublishedStub(
                    md5_file($file->getPathname()) ?: '',
                    md5_file($targetPath) ?: null,
                    $this->registryRecordFor($registry, $normalizedPath),
                    $force,
                );

                if ($decision === self::STUB_OPTED_OUT) {
                    $this->skipped[] = $relativePath;

                    continue;
                }

                // No record, a file on disk that differs, and a registry that
                // knows what this application was given: the kit has never
                // shipped this path here, so the file is the consumer's and it
                // is preserved and reported rather than overwritten.
                //
                // Both boundaries stay exactly where they were. `--force`
                // never reaches here — decidePublishedStub() answers WRITE for
                // it first, the same escape hatch MODIFIED has always had. And
                // without an authoritative registry (first install, or a resume
                // of one) UNTRACKED still falls through and publishes the
                // scaffold, because there every path is untracked.
                if ($decision === self::STUB_UNTRACKED && $registryIsAuthoritative) {
                    $this->preserved[] = $normalizedPath;

                    continue;
                }

                if ($decision === self::STUB_UP_TO_DATE || $decision === self::STUB_MODIFIED) {
                    $this->preserved[] = $normalizedPath;

                    continue;
                }
            }

            // --dry-run records the decision and copies nothing; the plan the
            // operator reads is therefore the exact set this loop would write.
            if (! $this->dryRun) {
                $this->files->copy($file->getPathname(), $targetPath);
            }

            $this->published[] = $relativePath;
        }
    }

    /**
     * Detect if this is the first install by checking for the hash registry file.
     * The registry is written at the end of install, so its absence means no prior install.
     */
    private function isFirstInstall(): bool
    {
        return ! $this->files->exists($this->hashRegistryPath());
    }

    /**
     * Merge the stub package.json into the application's package.json.
     *
     * Strategy: stub version wins for shared dependency versions. User-added
     * dependencies (and any extra root-level keys) are preserved.
     */
    private function mergePackageJson(): void
    {
        $stubPath = StarterKitServiceProvider::stubsPath('package.json');
        $targetPath = base_path('package.json');

        if (! $this->files->exists($stubPath)) {
            return;
        }

        if (! $this->files->exists($targetPath)) {
            $this->files->copy($stubPath, $targetPath);

            return;
        }

        /** @var array<string, mixed>|null $stub */
        $stub = json_decode($this->files->get($stubPath), true);
        /** @var array<string, mixed>|null $current */
        $current = json_decode($this->files->get($targetPath), true);

        if (! is_array($stub) || ! is_array($current)) {
            // Malformed JSON — fall back to stub to guarantee a working build.
            $this->files->copy($stubPath, $targetPath);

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

            $mergedSection = array_merge($currentSection, $stubSection);
            // Scripts keep the consumer's order; dependency maps are sorted like npm writes them.
            if ($section !== 'scripts') {
                ksort($mergedSection);
            }
            $merged[$section] = $mergedSection;
        }

        $this->files->put(
            $targetPath,
            json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );
    }

    /**
     * Paths within the stubs directory to skip during publish.
     * Returned as relative paths under stubsPath() with forward slashes.
     *
     * @return list<string>
     */
    private function getSkipPaths(): array
    {
        $skip = [];

        if ($this->option('without-ai-skill')) {
            $skip[] = '.claude/skills/';
        }

        return $skip;
    }

    /**
     * Build/generated/dependency/OS-junk files that must never be copied into a
     * consumer app nor recorded in the hash registry.
     *
     * These are reproduced locally (npm install, vite build, wayfinder/unplugin
     * codegen) and are never the kit's source of truth. Matching is done by
     * directory prefix, exact generated-file name, and `.DS_Store` basename at any
     * depth. `resources/js/env.d.ts` is hand-written and intentionally NOT matched.
     */
    private function isIgnoredStubFile(string $normalizedPath): bool
    {
        $ignoredPrefixes = [
            'node_modules/',
            'public/build/',
            'bootstrap/ssr/',
            'resources/js/routes/',
            'vendor/',
        ];

        foreach ($ignoredPrefixes as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return true;
            }
        }

        // Generated type declarations (unplugin auto-import / components resolver)
        // and the theme resolver's generated manifest (sk-theme-build.mjs output).
        // package-lock.json: the stub-side npm lockfile must never land in a consumer
        // app — installFrontend() regenerates it via `npm install`, and copying the
        // kit's lock would pin the consumer to the kit's exact dependency graph and
        // break `npm ci` against their own package.json.
        $ignoredExact = [
            'auto-imports.d.ts',
            'components.d.ts',
            'resources/css/theme/_active.css',
            'package-lock.json',
        ];

        if (in_array($normalizedPath, $ignoredExact, true)) {
            return true;
        }

        return basename($normalizedPath) === '.DS_Store';
    }

    /**
     * Check if a path is user-customizable and should be preserved on re-install.
     * Only these paths are skipped when the file already exists (without --force).
     * Everything else is always overwritten to ensure a working installation.
     */
    private function isPreservable(string $relativePath): bool
    {
        $normalized = str_replace('\\', '/', $relativePath);

        foreach ($this->preservablePaths as $path) {
            if (str_starts_with($normalized, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ensure the project's .gitignore contains the kit's full ignore set.
     *
     * Reads the existing file (an empty string when absent), merges in any
     * missing entries, and writes back only when something changed.
     */
    private function ensureGitignore(): void
    {
        $path = base_path('.gitignore');

        $existing = $this->files->exists($path) ? $this->files->get($path) : '';

        $merged = $this->buildGitignoreContent($existing);

        if ($merged === $existing) {
            return;
        }

        $this->files->put($path, $merged);
    }

    /**
     * Merge the desired ignore groups into existing .gitignore content.
     *
     * Only entries not already present (compared line-by-line, trimmed) are
     * appended, grouped under their category header. Existing lines — Laravel
     * defaults and any user-added entries — are preserved verbatim. Returns the
     * input unchanged when nothing is missing, which makes the operation
     * idempotent.
     */
    private function buildGitignoreContent(string $existing): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $existing) ?: [];
        $present = array_map('trim', $lines);

        $blocks = [];

        foreach ($this->gitignoreGroups as $label => $entries) {
            $missing = array_values(array_filter(
                $entries,
                static fn (string $entry): bool => ! in_array($entry, $present, true),
            ));

            if ($missing === []) {
                continue;
            }

            $blocks[] = "# ---- {$label} ----\n".implode("\n", $missing);
        }

        if ($blocks === []) {
            return $existing;
        }

        $appendix = implode("\n\n", $blocks)."\n";

        if (trim($existing) === '') {
            return $appendix;
        }

        return rtrim($existing, "\n")."\n\n".$appendix;
    }
}
