<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Console\Commands\InstallCommand;

use function Laravel\Prompts\confirm;

/**
 * Fail-closed detection of an application the kit is already installed in.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait DetectsExistingApplication
{
    /**
     * Observable evidence that the kit has ALREADY been installed into this
     * application, independent of the git-ignored hash registry.
     *
     * Each returned string is a complete, operator-readable sentence naming the
     * exact path or table it tripped on, because the whole value of the stop is
     * that it can be judged in one read: either the operator recognises the file
     * as their own installed app, or they see a coincidence and re-run with
     * --force.
     *
     * Any single marker is sufficient. They are cheap and ordered cheapest
     * first, but all of them are collected rather than short-circuited — a stop
     * that names one file when four exist reads like a false positive.
     *
     * @return list<string>
     */
    private function detectExistingApp(): array
    {
        return array_merge(
            $this->detectPublishedTargetMarkers(base_path()),
            $this->detectComposerLockMarkers(base_path()),
            $this->detectKitSchemaMarkers(),
        );
    }

    /**
     * Published files/directories that only this kit creates. Takes the base
     * path as an argument rather than calling base_path() so it is testable
     * against a temporary directory.
     *
     * @return list<string>
     */
    private function detectPublishedTargetMarkers(string $basePath): array
    {
        $base = rtrim(str_replace('\\', '/', $basePath), '/');
        $markers = [];

        foreach (self::EXISTING_APP_FILE_MARKERS as $relative) {
            if ($this->files->isFile($base.'/'.$relative)) {
                $markers[] = $relative.' — published by sk:install; a stock Laravel app has no such file';
            }
        }

        foreach (self::EXISTING_APP_DIRECTORY_MARKERS as $relative) {
            $path = $base.'/'.$relative;

            if (! $this->files->isDirectory($path)) {
                continue;
            }

            $count = $this->countFilesUnder($path);

            if ($count === 0) {
                continue;
            }

            $markers[] = $count === null
                ? $relative.'/ — published by sk:install; present but not readable for inspection'
                : sprintf(
                    '%s/ — published by sk:install; %d file(s) present, a stock Laravel app has no such directory',
                    $relative,
                    $count,
                );
        }

        return $markers;
    }

    /**
     * Number of files under $path, or null when the directory exists but cannot
     * be read.
     *
     * Null is deliberately not folded into 0. A directory the installer cannot
     * inspect is not evidence of absence, and an unhandled iterator exception
     * here would surface as a stack trace ahead of the install's own error
     * handling. Callers treat null as "present" — the fail-closed reading.
     */
    private function countFilesUnder(string $path): ?int
    {
        try {
            return count($this->files->allFiles($path, true));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The kit's own DDD tree under app/Domain/ alongside a composer.lock entry
     * for the package.
     *
     * The composer.lock entry alone proves nothing — a FIRST install is by
     * definition run right after `composer require`, so the entry is always
     * there. app/Domain/ is what makes the pair specific: a stock Laravel
     * application has no such directory, and this kit is what puts one there
     * (published stubs plus the User/Role eject). Requiring both keeps the
     * marker off a project that merely required the package and has not
     * installed it yet.
     *
     * @return list<string>
     */
    private function detectComposerLockMarkers(string $basePath): array
    {
        $base = rtrim(str_replace('\\', '/', $basePath), '/');
        $lockPath = $base.'/composer.lock';
        $domainPath = $base.'/app/Domain';

        if (! $this->files->isFile($lockPath) || ! $this->files->isDirectory($domainPath)) {
            return [];
        }

        $domainFiles = $this->countFilesUnder($domainPath);

        if ($domainFiles === 0) {
            return [];
        }

        try {
            $lock = $this->files->get($lockPath);
        } catch (\Throwable) {
            // An unreadable composer.lock leaves this marker unprovable. The
            // published-target and schema markers are unaffected, so the guard
            // still has evidence to work from.
            return [];
        }

        if (! str_contains($lock, '"'.self::PACKAGE_NAME.'"')) {
            return [];
        }

        return [sprintf(
            'app/Domain/ — %s of kit domain code, with composer.lock listing %s',
            $domainFiles === null ? 'present but not readable for inspection' : $domainFiles.' file(s)',
            self::PACKAGE_NAME,
        )];
    }

    /**
     * Kit tables in a reachable schema.
     *
     * An UNREACHABLE database is never an error and never a marker: the install
     * is frequently run before DB_* is configured at all, and turning that into
     * a hard stop would break the ordinary first install this guard exists to
     * protect. Every driver failure — no credentials, no server, no driver
     * extension, a database that does not exist yet — lands in the same catch
     * and yields "no evidence".
     *
     * @return list<string>
     */
    private function detectKitSchemaMarkers(): array
    {
        try {
            $connection = DB::connection();
            $connection->getPdo();
        } catch (\Throwable) {
            return [];
        }

        $markers = [];

        foreach (self::KIT_SCHEMA_TABLES as $table) {
            try {
                if (Schema::hasTable($table)) {
                    $markers[] = sprintf(
                        'database table `%s` on connection `%s` — created by the kit\'s migrations',
                        $table,
                        $connection->getName(),
                    );
                }
            } catch (\Throwable) {
                // The connection opened but the schema is not introspectable
                // (permissions, a dropped database mid-check). Report what was
                // found so far rather than inventing evidence either way.
                return $markers;
            }
        }

        return $markers;
    }

    /**
     * Refuse the install and tell the operator exactly what was found and which
     * command they actually want. Nothing has been written at this point.
     *
     * @param  list<string>  $markers
     */
    private function renderExistingAppStop(array $markers): void
    {
        $this->newLine();
        $this->components->error('This application already looks installed — nothing was written.');
        $this->newLine();

        $this->line('  <fg=yellow>Evidence found:</>');
        foreach ($markers as $marker) {
            $this->line('    <fg=red>•</> <fg=white>'.$marker.'</>');
        }

        $this->newLine();
        $this->line('  <fg=gray>The tracking registry is missing:</>');
        $this->line('  <fg=gray>  '.$this->hashRegistryPath().'</>');
        $this->line('  <fg=gray>That file is how sk:install tells a first install from a re-run, and it is</>');
        $this->line('  <fg=gray>git-ignored — a stateless deploy or a cleared storage/ directory loses it.</>');
        $this->line('  <fg=gray>Continuing would publish over the paths above and take the first-install-only</>');
        $this->line('  <fg=gray>branches (default-domain eject, first-install .env seeding) on an app that</>');
        $this->line('  <fg=gray>already has data.</>');

        $this->newLine();
        $this->line('  <fg=yellow>What you probably want:</>');
        $this->components->twoColumnDetail(
            '<fg=cyan>php artisan sk:update</>',
            '<fg=gray>update an app that is already installed</>',
        );
        $this->components->twoColumnDetail(
            '<fg=cyan>php artisan sk:install --adopt</>',
            '<fg=gray>rebuild the registry only — copies no file, runs no migration, touches no .env</>',
        );
        $this->components->twoColumnDetail(
            '<fg=cyan>php artisan sk:install --adopt --dry-run</>',
            '<fg=gray>show what --adopt would record, write nothing</>',
        );

        $this->newLine();
        $this->line('  <fg=yellow>If this really is a fresh project and the evidence is a coincidence:</>');
        $this->line('  <fg=gray>remove or rename the exact path(s)/table(s) named above, then re-run</>');
        $this->line('  <fg=gray>sk:install normally — that keeps the full first-install behaviour.</>');
        $this->line('  <fg=gray>--force also proceeds, but read it as "overwrite the paths listed above", and</>');
        $this->line('  <fg=gray>note that a forced run is NOT treated as a first install.</>');
        $this->newLine();
    }

    /**
     * --force over a detected installation. The operator asked for it, so the
     * run continues — but the paths that are about to be overwritten are named
     * first, and loudly.
     *
     * @param  list<string>  $markers
     */
    private function renderForcedOverExistingApp(array $markers): void
    {
        $this->newLine();
        $this->components->warn('--force: publishing over an application that already looks installed.');
        $this->newLine();

        $this->line('  <fg=yellow>These will be overwritten:</>');
        foreach ($markers as $marker) {
            $this->line('    <fg=red>•</> <fg=white>'.$marker.'</>');
        }

        $this->newLine();
        $this->line('  <fg=gray>Every published path except lang/ is replaced with the shipped stub.</>');
        $this->line('  <fg=gray>Your .env is still never overwritten, and because the kit was detected here</>');
        $this->line('  <fg=gray>this run is NOT treated as a first install: no default-domain eject and no</>');
        $this->line('  <fg=gray>first-install-only .env seeding.</>');
        $this->newLine();
    }

    /**
     * The hash registry says this app was already installed. Ask before
     * republishing over it — fail-closed under --no-interaction, since a
     * silent "yes" here is exactly the accidental-run risk this guards.
     */
    private function confirmReinstall(): bool
    {
        $this->newLine();
        $this->components->warn('This application is already installed — sk:install will republish files here.');
        $this->newLine();
        $this->line('  <fg=gray>Hash registry found at:</>');
        $this->line('  <fg=gray>  '.$this->hashRegistryPath().'</>');
        $this->line('  <fg=gray>Routine updates should use `php artisan sk:update` instead — it is the</>');
        $this->line('  <fg=gray>hash-tracked path that refreshes stubs without clobbering your edits.</>');
        $this->newLine();

        if ($this->option('no-interaction')) {
            $this->components->error('Refusing to re-install without confirmation. Pass --force to proceed non-interactively.');

            return false;
        }

        return confirm('Continue and republish over this installed application?', default: false);
    }
}
