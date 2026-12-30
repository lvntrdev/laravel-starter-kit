<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Lvntr\StarterKit\Console\Doctor\Checks\RedisConnectionCheck;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Support\Encryption\DataEncrypterFactory;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Database settings, the .env file and the encryption keys written into it.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait ConfiguresEnvironment
{
    /**
     * Configure database connection interactively.
     */
    private function configureDatabaseStep(): void
    {
        if ($this->option('no-interaction')) {
            return;
        }

        // Prefill from the existing .env so an app that already points at
        // MySQL/MariaDB is not re-asked for values it already has.
        $envPath = base_path('.env');
        $current = $this->files->exists($envPath)
            ? Dotenv::parse($this->files->get($envPath))
            : [];
        $currentDriver = $current['DB_CONNECTION'] ?? null;
        $hasMysqlEnv = in_array($currentDriver, ['mysql', 'mariadb'], true);

        $label = $hasMysqlEnv
            ? sprintf(
                'Change database connection? (.env: %s %s@%s:%s/%s)',
                $currentDriver,
                $current['DB_USERNAME'] ?? '',
                $current['DB_HOST'] ?? '',
                $current['DB_PORT'] ?? '',
                $current['DB_DATABASE'] ?? '',
            )
            : 'Configure database connection?';

        if (! confirm($label, default: ! $hasMysqlEnv)) {
            // Keeping .env: the app may have booted before ensureEnvFile()
            // seeded it, so push the kept values into the running config too.
            if ($hasMysqlEnv) {
                $this->applyDatabaseConfig($currentDriver, $current);
            }

            return;
        }

        $this->newLine();

        $driver = select(
            label: 'Database driver',
            options: [
                'mysql' => 'MySQL',
                'mariadb' => 'MariaDB',
            ],
            default: $hasMysqlEnv ? $currentDriver : 'mysql',
        );

        $envValues = ['DB_CONNECTION' => $driver];

        $host = text(label: 'Database host', default: $current['DB_HOST'] ?? '127.0.0.1', required: true);
        $port = text(label: 'Database port', default: $current['DB_PORT'] ?? '3306', required: true);
        $database = text(label: 'Database name', default: $current['DB_DATABASE'] ?? 'starter_kit', required: true);
        $username = text(label: 'Database username', default: $current['DB_USERNAME'] ?? 'root', required: true);
        // Masked, never prefilled: a blank answer keeps the password already in .env.
        $currentPassword = $current['DB_PASSWORD'] ?? '';
        $password = password(
            label: 'Database password',
            hint: $currentPassword !== '' ? 'Leave blank to keep the current password.' : '',
        );
        $password = $password === '' ? $currentPassword : $password;

        $envValues['DB_HOST'] = $host;
        $envValues['DB_PORT'] = $port;
        $envValues['DB_DATABASE'] = $database;
        $envValues['DB_USERNAME'] = $username;
        $envValues['DB_PASSWORD'] = $password;

        // Write to .env
        $this->updateEnvFile($envValues);

        $this->applyDatabaseConfig($driver, $envValues);

        // The connection itself is tested by requireDatabaseConnection(), which
        // handle() calls right after this step.
        $this->newLine();
        $this->components->info('Database settings written to .env.');
    }

    /**
     * Point the running app at the given DB_* values and drop the old
     * connection, so requireDatabaseConnection() tests what .env says.
     *
     * @param  array<string, string>  $env
     */
    private function applyDatabaseConfig(string $driver, array $env): void
    {
        $config = $this->laravel['config'];
        $config->set('database.default', $driver);

        foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'database' => 'DB_DATABASE', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $field => $key) {
            $config->set("database.connections.{$driver}.{$field}", $env[$key] ?? '');
        }

        DB::purge();
    }

    /**
     * Update values in the .env file.
     *
     * Rewrites one line per key and leaves every other byte of the file alone;
     * the whole body is only ever handed to the atomic writer, never truncated
     * in place. The seed branch is reachable only when .env does not exist —
     * this method must not be able to replace an existing file either.
     *
     * @param  array<string, string>  $values
     */
    private function updateEnvFile(array $values): void
    {
        $envPath = base_path('.env');

        if (! $this->files->exists($envPath)) {
            $examplePath = base_path('.env.example');
            $this->putEnvAtomically(
                $envPath,
                $this->files->exists($examplePath) ? $this->files->get($examplePath) : '',
            );
        }

        $content = $this->files->get($envPath);

        foreach ($values as $key => $value) {
            // Quote a value that is empty or holds a character dotenv treats
            // specially, escaping what stays special inside double quotes. An
            // unescaped `${NAME}` would be interpolated on the next boot.
            $escapedValue = $value;
            if ($value === '' || preg_match('/[\s#"\'\\\\$]/', $value) === 1) {
                $escapedValue = '"'.addcslashes($value, '"\\$').'"';
            }

            if (preg_match("/^{$key}=.*/m", $content)) {
                // Replaced through a callback, never as a replacement STRING: a
                // password containing $1 or \1 would otherwise be read as a
                // backreference and silently written to disk mangled (or empty),
                // locking the operator out of their own database. Same reasoning
                // as replaceOrAppendEnvLine() below.
                $content = preg_replace_callback(
                    "/^{$key}=.*/m",
                    static fn (): string => "{$key}={$escapedValue}",
                    $content,
                ) ?? $content;
            } else {
                // Add new key
                $content .= "\n{$key}={$escapedValue}";
            }
        }

        $this->putEnvAtomically($envPath, $content);
    }

    /**
     * Ensure the consumer's .env exists and carries every key the kit ships in
     * .env.example.
     *
     * AN EXISTING .env IS NEVER OVERWRITTEN — not on a re-install, and not on a
     * first install either. It used to be: a first install copied .env.example
     * over whatever was there, which on the ordinary `composer create-project`
     * shape (a Laravel app that already has a .env) destroyed the operator's
     * DB_PASSWORD and, far worse, their APP_KEY — and APP_KEY is what every
     * already-encrypted row and every live session is readable through. There
     * is no undo for that and no copy of the value anywhere else, so the copy
     * branch is now reachable only when the file genuinely does not exist.
     *
     * The first-install intent survives without the overwrite: $isFirstInstall
     * is handed to the merge, which seeds the FIRST_INSTALL_ONLY_ENV_KEYS a
     * brand-new project is supposed to start with — but only where the key is
     * absent. The one exception to "no existing value is rewritten" is
     * applyFirstInstallDefaults(): on a first install, two lines still holding
     * Laravel's untouched default move to the kit's default.
     *
     * Finally APP_KEY is generated when blank so the app boots.
     *
     * @return bool False only when APP_KEY generation itself failed — an app
     *              without an APP_KEY cannot boot, let alone encrypt anything,
     *              so the caller treats it as a failed step.
     */
    private function ensureEnvFile(bool $isFirstInstall = false): bool
    {
        $envPath = base_path('.env');
        $examplePath = base_path('.env.example');

        // Nothing to seed from. The publish step is expected to have placed the
        // kit's .env.example, so reaching here means a malformed install.
        if (! $this->files->exists($examplePath)) {
            return true;
        }

        $newFile = ! $this->files->exists($envPath);
        if (! $newFile) {
            $this->mergeMissingEnvKeys($envPath, $examplePath, $isFirstInstall);

            if ($isFirstInstall) {
                $this->applyFirstInstallDefaults($envPath);
            }
        } else {
            // Seeded atomically as well: a half-written .env left behind by an
            // interrupted run would count as "present" on the next attempt and
            // never be re-seeded, which is the same dead end from the other
            // direction.
            $content = $this->files->get($examplePath);

            // The kit's example ships CACHE_STORE=redis; same rule as below.
            if (preg_match('/^CACHE_STORE=redis[ \t]*\r?$/m', $content) === 1 && ! $this->redisAnswers()) {
                $content = preg_replace('/^CACHE_STORE=redis(?=[ \t]*\r?$)/m', 'CACHE_STORE=database', $content) ?? $content;
            }

            $this->putEnvAtomically($envPath, $content);
        }

        if (! $this->ensureAppKey($envPath)) {
            return false;
        }

        if ($newFile || $isFirstInstall) {
            $this->ensureSiteDefaults($envPath);
        }

        return true;
    }

    /**
     * Write $content to $path through a temp file in the SAME directory, then
     * rename() it over the target.
     *
     * Every .env writer in this command goes through here. A plain put() opens
     * the real file with O_TRUNC: an install interrupted between the truncate
     * and the write (Ctrl-C, OOM kill, a full disk) leaves a truncated or empty
     * .env, and the credentials that were in it are gone. rename() within one
     * filesystem is atomic, so the file on disk is only ever the old body or
     * the complete new one.
     *
     * The mode of the existing file is carried over; a file being created gets
     * 0600, and the temp file is chmod-ed before the body is written so the
     * credentials are never briefly readable under a permissive umask.
     *
     * A SYMLINKED .env is followed, not replaced. Zero-downtime deployers
     * (Envoyer, Deployer, Capistrano) symlink the release's .env at one shared
     * file; rename() would swap out the LINK, leaving the shared credentials
     * orphaned and this release reading a private copy that the next deploy
     * never sees. realpath() resolves to the file the operator actually
     * maintains and the swap happens there — same directory, so still one
     * filesystem and still atomic.
     */
    private function putEnvAtomically(string $path, string $content): void
    {
        // false for a path that does not exist yet (and for a dangling link,
        // where there is no target to write through anyway).
        $target = realpath($path) ?: $path;

        $temp = dirname($target).'/.env.sk-tmp-'.bin2hex(random_bytes(8));

        $targetExists = $this->files->exists($target);

        $perms = $targetExists ? @fileperms($target) : false;
        $mode = $perms === false ? 0600 : ($perms & 0777);

        // Ownership has to be carried too, not just the mode. A `sudo php
        // artisan sk:install` over an app whose .env is www-data:www-data would
        // otherwise rename a root-owned file into place and the web user could
        // no longer read it — the in-place put() this writer replaced preserved
        // the owner implicitly, because it never created a new inode.
        $owner = $targetExists ? @fileowner($target) : false;
        $group = $targetExists ? @filegroup($target) : false;

        try {
            // 'x' fails rather than clobbering, so a colliding name can never
            // cost us a file we did not create.
            $handle = @fopen($temp, 'x');

            if ($handle === false) {
                throw new \RuntimeException('Could not create a temporary .env file at ['.$temp.'].');
            }

            try {
                @chmod($temp, $mode);

                // Best-effort: only root can hand a file to another user, and a
                // non-root run already owns the file it is replacing.
                if ($group !== false) {
                    @chgrp($temp, $group);
                }

                if ($owner !== false) {
                    @chown($temp, $owner);
                }

                if (fwrite($handle, $content) !== strlen($content)) {
                    throw new \RuntimeException('Could not write the temporary .env file at ['.$temp.'].');
                }

                // Flush userland + kernel buffers before the rename, so a crash
                // right after it cannot leave a correctly named but empty file.
                fflush($handle);
                @fsync($handle);
            } finally {
                fclose($handle);
            }

            if (! @rename($temp, $target)) {
                throw new \RuntimeException('Could not move the temporary .env file into place at ['.$target.'].');
            }
        } finally {
            // Only reachable when the rename did not happen; a successful
            // rename leaves nothing behind.
            if ($this->files->exists($temp)) {
                $this->files->delete($temp);
            }
        }
    }

    /**
     * Move Laravel's untouched defaults to the kit's on a first install.
     *
     * `laravel new` writes its own .env before the kit arrives, so the merge
     * finds LOG_STACK and CACHE_STORE already present and the values shipped in
     * .env.example never land. The redis cache is only chosen when Redis
     * answers, since a cache store that cannot connect breaks every request.
     */
    private function applyFirstInstallDefaults(string $envPath): void
    {
        $current = $this->files->get($envPath);

        $redisReachable = preg_match('/^CACHE_STORE=database[ \t]*\r?$/m', $current) === 1
            && $this->redisAnswers();

        $updated = $this->upgradeStockEnvValues($current, $redisReachable);

        if ($updated === $current) {
            return;
        }

        $this->putEnvAtomically($envPath, $updated);

        $changed = array_diff(explode("\n", $updated), explode("\n", $current));

        $this->components->info('Laravel defaults in .env replaced with the kit defaults: '.implode(', ', array_map(trim(...), $changed)));
    }

    private function redisAnswers(): bool
    {
        try {
            foreach (RedisConnectionCheck::connectionsInUse(cache: true, session: false) as $connection) {
                RedisConnectionCheck::probe($connection);
            }

            return true;
        } catch (\Throwable) {
            $this->components->warn('Redis did not answer: CACHE_STORE is left on database. Set CACHE_STORE=redis in .env once Redis is available.');

            return false;
        }
    }

    /**
     * Only a line holding exactly the stock value is replaced; anything else is
     * the operator's choice. SESSION_DRIVER is left out on purpose: the browser
     * session list and session revocation work on the database driver only.
     */
    private function upgradeStockEnvValues(string $content, bool $redisReachable): string
    {
        $defaults = ['LOG_STACK' => ['single', 'daily']];

        if ($redisReachable) {
            $defaults['CACHE_STORE'] = ['database', 'redis'];
        }

        foreach ($defaults as $key => [$stock, $kit]) {
            $content = preg_replace("/^{$key}={$stock}(?=[ \t]*\r?$)/m", "{$key}={$kit}", $content) ?? $content;
        }

        return $content;
    }

    /** Never rotate namespaces on an existing site: workers and sessions still use them. */
    private function ensureSiteDefaults(string $envPath): void
    {
        $content = $original = $this->files->get($envPath);
        $slug = Str::slug(basename(base_path()), '_') ?: 'app';
        $site = 'sk_'.$slug.'_'.bin2hex(random_bytes(6));
        $defaults = [
            'CACHE_PREFIX' => $site.'_cache_',
            'REDIS_PREFIX' => $site.'_redis_',
            'HORIZON_PREFIX' => $site.'_horizon:',
            'SESSION_COOKIE' => $site.'_session',
        ];

        // An explicit URL can point at a remote renderer. Don't shadow it.
        if (! preg_match($this->envAssignmentPattern('INERTIA_SSR_URL'), $content)) {
            $defaults['INERTIA_SSR_PORT'] = null;
        }

        foreach ($defaults as $key => $value) {
            // Preserve operator values, including references interpolated on the next boot.
            if (preg_match($this->envAssignmentPattern($key), $content, $match)
                && ! in_array(trim($match[1]), ['', '""', "''"], true)) {
                continue;
            }

            $value ??= $this->availableSsrPort();
            $content = $this->replaceOrAppendEnvLine($content, $key, $key.'='.$value);
        }

        if ($content !== $original) {
            $this->putEnvAtomically($envPath, $content);
        }
    }

    private function availableSsrPort(): string
    {
        // Check availability without contacting or stopping a running renderer.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $port = random_int(14000, 29999);
            $socket = @stream_socket_server("tcp://127.0.0.1:{$port}");
            if ($socket !== false) {
                fclose($socket);

                return (string) $port;
            }
        }

        $this->components->warn('Could not verify an available SSR port. Check INERTIA_SSR_PORT before enabling SSR.');

        return (string) random_int(14000, 29999);
    }

    /**
     * Append keys present in .env.example but absent from .env, preserving the
     * user's existing lines and values. Comment/blank lines are ignored when
     * detecting keys; the missing lines are copied verbatim so their inline
     * comments and defaults survive.
     *
     * $isFirstInstall lifts the FIRST_INSTALL_ONLY_ENV_KEYS skip — see that
     * constant. It only ever adds an absent key; nothing existing is rewritten
     * on either path.
     */
    private function mergeMissingEnvKeys(string $envPath, string $examplePath, bool $isFirstInstall = false): void
    {
        $current = $this->files->get($envPath);

        $merged = $this->buildMergedEnvContent(
            $current,
            $this->files->get($examplePath),
            $isFirstInstall,
        );

        if ($merged === null) {
            return;
        }

        $this->putEnvAtomically($envPath, $merged);

        // Key NAMES only. The added lines come from .env.example, so their
        // values are the shipped defaults rather than anything sensitive, but
        // printing a name is the whole point here and printing a value never is.
        $added = array_keys(array_diff_key(
            $this->parseEnvKeys($merged),
            $this->parseEnvKeys($current),
        ));

        if ($added !== []) {
            $this->components->info(sprintf(
                'Added %d missing key(s) to .env (existing values untouched): %s',
                count($added),
                implode(', ', $added),
            ));
        }
    }

    /**
     * Compute the merged .env body, appending any example key absent from the
     * current .env under a kit header. Returns null when nothing is missing so
     * the caller can skip the write (making the operation idempotent).
     *
     * Keys in self::FIRST_INSTALL_ONLY_ENV_KEYS are skipped unless
     * $isFirstInstall says this is a brand-new project. That flag is the whole
     * mechanism behind "new installs get it, existing ones do not", now that an
     * existing .env is never overwritten and every install reaches this merge.
     * Even on a first install the key is only ADDED when absent, so an operator
     * who pre-set one keeps their value.
     *
     * Pure string-in / string-out — no filesystem access — so it can be unit
     * tested in isolation.
     */
    private function buildMergedEnvContent(string $envContent, string $exampleContent, bool $isFirstInstall = false): ?string
    {
        $existing = $this->parseEnvKeys($envContent);
        $exampleLines = preg_split('/\r\n|\r|\n/', $exampleContent) ?: [];

        $missing = [];
        foreach ($exampleLines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }

            $key = trim(explode('=', $trimmed, 2)[0]);

            if (! $isFirstInstall && in_array($key, self::FIRST_INSTALL_ONLY_ENV_KEYS, strict: true)) {
                continue;
            }

            if ($key !== '' && ! array_key_exists($key, $existing)) {
                $missing[] = $line;
            }
        }

        if ($missing === []) {
            return null;
        }

        return rtrim($envContent, "\n")
            ."\n\n# ---- Lvntr Starter Kit ----\n"
            .implode("\n", $missing)."\n";
    }

    /**
     * Parse an .env body into a set of declared keys, ignoring comment and
     * blank lines.
     *
     * @return array<string, true>
     */
    private function parseEnvKeys(string $content): array
    {
        $keys = [];

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }

            $keys[trim(explode('=', $trimmed, 2)[0])] = true;
        }

        return $keys;
    }

    /**
     * Generate APP_KEY via artisan when the .env value is blank, so a freshly
     * seeded environment boots without a manual `key:generate`.
     *
     * @return bool Whether an APP_KEY is now present (true when one already was).
     */
    private function ensureAppKey(string $envPath): bool
    {
        $content = $this->files->get($envPath);

        // A non-empty APP_KEY is already set — leave it untouched.
        if (preg_match('/^APP_KEY=.+$/m', $content)) {
            return true;
        }

        return $this->runArtisan('key:generate', ['--force' => true]);
    }

    /**
     * Seed a dedicated DATA_ENCRYPTION_KEY, on a FIRST install only.
     *
     * WHY THIS IS NOT JUST A BLANK CHECK. The blank check alone is not the
     * safety property here — $isFirstInstall is. On a re-install of a populated
     * app the key is blank too (FIRST_INSTALL_ONLY_ENV_KEYS keeps the merge
     * from ever writing the line), and generating one there would silently move
     * the WRITE key off APP_KEY on a live install. That does not lose data —
     * DataEncrypterFactory keeps APP_KEY last in the read chain — but it splits
     * the ciphertext across two keys behind the operator's back, with no
     * `encryption:rekey` run and nothing in DATA_ENCRYPTION_PREVIOUS_KEYS to
     * describe the split. Adoption on an existing app is an explicit
     * `php artisan encryption:key`, which preserves the current key first.
     *
     * On a first install the reasoning inverts: there is no prior key and no
     * encrypted row (ensureEnvFile() has just seeded the kit's keys, and the
     * blank check below still holds if a value was somehow already there), and
     * a key generated here is the one every value will ever have been written
     * with. Nothing is added to DATA_ENCRYPTION_PREVIOUS_KEYS on
     * purpose — a fresh install has no retired key, and copying APP_KEY in
     * there would duplicate that secret into a second env var and keep it a
     * valid data key forever, including after APP_KEY is rotated.
     *
     * APP_KEY is never touched: the rewrite is compared against the original
     * before the write, and a mismatch aborts with nothing on disk. The key is
     * written to .env and never printed, logged or echoed.
     */
    private function ensureDataEncryptionKey(string $envPath, bool $isFirstInstall): void
    {
        if (! $isFirstInstall || ! $this->files->exists($envPath)) {
            return;
        }

        $content = $this->files->get($envPath);

        // A non-blank value already in the file wins — a re-run or a resumed
        // first install that already generated a key must keep it, or every row
        // written in between becomes unreadable. The LAST assignment is read,
        // not the first: Laravel's dotenv repository only protects variables
        // defined OUTSIDE the file, so a later duplicate line inside .env is
        // what the running app ends up with.
        $existing = preg_match_all(
            $this->envAssignmentPattern(DataEncrypterFactory::PRIMARY_ENV_KEY),
            $content,
            $matches,
        ) > 0 ? trim((string) end($matches[1])) : '';

        if ($existing !== '') {
            return;
        }

        $cipher = (new DataEncrypterFactory)->cipher();

        // Encrypter::generateKey() falls back to 32 bytes for a cipher it does
        // not know, which writes a key every later read rejects. Probe with NUL
        // bytes (no real material on this path) and skip rather than write a
        // key that would break the app; the factory then stays on the APP_KEY
        // fallback, which is the pre-feature behaviour.
        if (! Encrypter::supported(str_repeat("\0", 16), $cipher)
            && ! Encrypter::supported(str_repeat("\0", 32), $cipher)) {
            $this->components->warn(
                'Cipher ['.$cipher.'] is not supported, so no '.DataEncrypterFactory::PRIMARY_ENV_KEY
                .' was generated. The app falls back to '.DataEncrypterFactory::APP_ENV_KEY
                .'; fix the cipher and run `php artisan encryption:key`.'
            );

            return;
        }

        $value = 'base64:'.base64_encode(Encrypter::generateKey($cipher));

        $line = DataEncrypterFactory::PRIMARY_ENV_KEY.'='.$value;

        $updated = $this->replaceOrAppendEnvLine($content, DataEncrypterFactory::PRIMARY_ENV_KEY, $line);

        // Fail closed on the candidate body, before it reaches disk. APP_KEY is
        // what keeps every pre-adoption row readable; a rewrite that moved it
        // would be silent, irreversible data loss.
        if ($this->appKeyLines($content) !== $this->appKeyLines($updated)) {
            $this->components->warn(
                'Skipped writing '.DataEncrypterFactory::PRIMARY_ENV_KEY.': the rewrite would have '
                .'modified an '.DataEncrypterFactory::APP_ENV_KEY.' line. Nothing was written.'
            );

            return;
        }

        $this->putEnvAtomically($envPath, $updated);

        // The install process has ALREADY booted with this key absent, so the
        // seeders that run later in this same run would otherwise encrypt every
        // sensitive setting under APP_KEY while the file on disk advertises a
        // dedicated key. Push the new value into the live config and drop the
        // memoised encrypter so the rest of THIS run writes with it.
        config(['starter-kit.encryption.key' => $value]);

        StarterKitServiceProvider::flushDataEncrypter();
    }

    /**
     * Replace every uncommented assignment of $key with $line, filling a
     * commented placeholder if that is all there is, appending otherwise.
     *
     * Every occurrence is rewritten, not just the first: phpdotenv lets a later
     * duplicate win, so leaving a stale line behind would hand the app a key
     * this method did not choose. preg_replace_callback keeps key material from
     * ever being read as a backreference.
     */
    private function replaceOrAppendEnvLine(string $content, string $key, string $line): string
    {
        $assignment = $this->envAssignmentPattern($key);

        if (preg_match($assignment, $content) === 1) {
            return (string) preg_replace_callback($assignment, static fn (): string => $line, $content);
        }

        $commented = '%^[ \t]*#[ \t]*(?:export[ \t]+)?'.preg_quote($key, '%').'[ \t]*=.*$%m';

        if (preg_match($commented, $content) === 1) {
            return (string) preg_replace_callback($commented, static fn (): string => $line, $content, 1);
        }

        return rtrim($content, "\n")."\n".$line."\n";
    }

    /**
     * Pattern matching an uncommented assignment of $key, capturing its value.
     */
    private function envAssignmentPattern(string $key): string
    {
        return '%^[ \t]*(?:export[ \t]+)?'.preg_quote($key, '%').'[ \t]*=(.*)$%m';
    }

    /**
     * Every APP_KEY assignment line, commented ones included, verbatim.
     *
     * Scoped to assignments so prose naming the key cannot trip the guard.
     *
     * @return list<string>
     */
    private function appKeyLines(string $content): array
    {
        preg_match_all(
            '%^[ \t]*#?[ \t]*(?:export[ \t]+)?'.preg_quote(DataEncrypterFactory::APP_ENV_KEY, '%').'[ \t]*=.*$%m',
            $content,
            $matches,
        );

        return $matches[0];
    }

    /**
     * Stop the install when the database cannot be reached.
     *
     * Deliberately not a checkpointed step(): it runs on every run, so a
     * `--resume` checks again. Throwing lands in handle()'s catch, which names
     * the step and prints the resume command.
     */
    private function requireDatabaseConnection(): void
    {
        $this->currentStep = 'Checking database connection';

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                'The database is not reachable: '.$e->getMessage().PHP_EOL
                .'  Create the database or fix the DB_* values in .env — the install cannot continue without it.',
                previous: $e,
            );
        }

        $this->components->twoColumnDetail($this->currentStep, '<fg=green>DONE</>');
        $this->currentStep = null;
    }
}
