<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\InstallCommand;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Migrations with the migrate:fresh guards, seeders and the first admin user.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait PreparesDatabase
{
    /**
     * Run migrations, with a narrowly guarded escape hatch for a database that
     * already holds tables.
     *
     * The destructive branch (migrate:fresh) exists for one situation: an
     * operator, at a real terminal, pointing an install at a database left
     * half-populated by an earlier aborted attempt. Every other shape —
     * automation, a deployed environment, a connection whose tables demonstrably
     * hold rows — takes the additive `migrate` path, and the reason the
     * destructive option is missing is printed rather than left to guesswork.
     *
     * Note what the gate does NOT check: whether this is a first install.
     * `destructiveMigrationBlockReason()` never asks, so an interactive
     * re-install onto an all-empty schema is offered the option too. That is
     * deliberate — the row probe is the guarantee that matters, and it blocks
     * the moment any table holds a row.
     *
     * A FIRST install is the exception to the row probe: `laravel new` runs the
     * stock migrations (and a visit writes a session row) before the kit ever
     * arrives, so "rows exist" is the normal state of a brand-new app, not a
     * sign of live data. There the typed confirmation is the guard.
     */
    private function runMigrations(bool $isFirstInstall = false): void
    {
        $appTables = $this->existingApplicationTables();

        if ($appTables !== []) {
            $schemaConflict = $this->usersTableSchemaConflict();

            $this->newLine();
            $this->components->warn('The database already contains tables.');

            if ($schemaConflict !== null) {
                $this->renderSchemaConflictNotice($schemaConflict);
            }

            $action = $this->chooseMigrationStrategy($appTables, $schemaConflict, $isFirstInstall);

            if ($action === 'skip') {
                $this->components->info('Migrations skipped.');

                return;
            }

            if ($action === 'fresh') {
                $this->step('Running migrate:fresh', function () {
                    return $this->runArtisan('migrate:fresh', ['--force' => true]);
                });

                return;
            }

            // The additive path against an incompatible `users` table is a
            // guaranteed foreign-key failure several migrations later, reported
            // by the driver as a bare SQLSTATE[HY000] 3780 that names two
            // columns and no cause. Fail HERE instead, while the reason and the
            // remedy can still be stated.
            if ($schemaConflict !== null) {
                $this->step('Running migrations', function () use ($schemaConflict): bool {
                    $this->stepFailureDetail = $this->schemaConflictFailureDetail($schemaConflict);

                    return false;
                });

                return;
            }
        }

        $this->step('Running migrations', function () {
            return $this->runArtisan('migrate', ['--force' => true]);
        });
    }

    /**
     * Decide how to proceed against a database that already holds tables.
     *
     * Returns 'fresh' only once the destructive option was both offered AND
     * confirmed by a typed answer; every other route resolves to the additive
     * 'migrate' or to 'skip'.
     *
     * @param  list<string>  $appTables
     * @param  string|null  $schemaConflict  Why the existing schema cannot host the kit, from {@see usersTableSchemaConflict()}
     * @return 'migrate'|'fresh'|'skip'
     */
    private function chooseMigrationStrategy(array $appTables, ?string $schemaConflict = null, bool $isFirstInstall = false): string
    {
        // A session with no human on the other end is never offered a
        // destructive branch and never has one selected for it. Deciding that
        // here, rather than leaning on select()'s non-interactive default, keeps
        // the guarantee independent of laravel/prompts internals: the Windows
        // and unit-test paths route through a Symfony fallback that resolves
        // defaults through a different code path than $interactive === false.
        if (! $this->canPrompt()) {
            $this->line('  <fg=gray>Non-interactive session — running pending migrations only; existing data is kept.</>');

            return 'migrate';
        }

        $blockReason = $this->destructiveMigrationBlockReason($appTables, $isFirstInstall);

        if ($blockReason !== null) {
            $this->line('  <fg=gray>The destructive "fresh" option is withheld: '.$blockReason.'.</>');
        }

        $action = select(
            label: 'How would you like to proceed?',
            options: $this->migrationStrategyOptions($blockReason === null, $schemaConflict !== null),
            default: 'migrate',
        );

        if ($action === 'skip') {
            return 'skip';
        }

        if ($action !== 'fresh') {
            return 'migrate';
        }

        // A refused destructive reset falls back to `migrate`, NOT to `skip`.
        // The two are not interchangeable: `skip` runs no migrations at all and
        // then lets the install walk on into seeders and permission seeding
        // against a schema that was never built, which is the half-install this
        // command was hardened to stop reporting as success. `migrate` is the
        // additive path the operator would have got by pressing Enter, and it
        // is what the changelog and UPGRADE guide promise for this case.
        //
        // $blockReason is re-checked rather than trusted: select() cannot return
        // an option that was never offered, but an irreversible drop must not
        // rest on that being true.
        if ($blockReason !== null) {
            return 'migrate';
        }

        if (! $this->confirmDestructiveReset()) {
            $this->line('  <fg=gray>Confirmation did not match — nothing was dropped, running pending migrations instead.</>');

            return 'migrate';
        }

        return 'fresh';
    }

    /**
     * The migration choices offered to the operator.
     *
     * `migrate` is always first AND always the default: the highlighted row of a
     * select is one Enter away, so the entry that destroys data must never
     * occupy it — whatever else is on the list. That holds even when the schema
     * probe knows `migrate` cannot succeed: the entry is LABELLED as doomed
     * rather than removed or demoted, because promoting the destructive row to
     * the default is a worse failure than an operator pressing Enter on a run
     * that stops with a named cause.
     *
     * @return array<string, string>
     */
    private function migrationStrategyOptions(bool $allowFresh, bool $schemaConflict = false): array
    {
        $options = ['migrate' => $schemaConflict
            ? 'Run pending migrations only — WILL FAIL: the existing schema is incompatible (see above)'
            : 'Run pending migrations only (keep existing data)'];

        if ($allowFresh) {
            $options['fresh'] = 'Drop all tables and run fresh migrations (ALL DATA WILL BE LOST)';
        }

        $options['skip'] = 'Skip migrations';

        return $options;
    }

    /**
     * Table names already present on the default connection, excluding the
     * migrations ledger.
     *
     * A connection that cannot be reached or read answers `[]`: a first install
     * against a database that is not up yet must not be pushed down the
     * "existing tables" branch — `migrate` reports that failure with a far
     * better message than this probe could.
     *
     * The connection prefix is STRIPPED here. `Schema::getTables()` reports the
     * real names the database carries, prefix included, while every consumer of
     * this list speaks the query-builder's language: `DB::table()` re-applies
     * the prefix itself, so passing a prefixed name back to it asks for
     * `pfx_pfx_users` and throws. On a prefixed connection that turned the
     * fail-closed row probe into a permanent block with a false reason, and hid
     * the `migrations` ledger from the filter below.
     *
     * @return list<string>
     */
    private function existingApplicationTables(): array
    {
        try {
            // Scoped to the connection's own schema: with no argument, MySQL
            // reports the tables of EVERY database on the server, and a table
            // from a neighbouring app then fails the row probe as "unreadable".
            $tables = Schema::getTables(Schema::getCurrentSchemaListing());
        } catch (\Throwable) {
            return [];
        }

        $prefix = (string) DB::getTablePrefix();
        $names = [];

        foreach ($tables as $table) {
            $name = $table['name'];

            if ($prefix !== '' && str_starts_with($name, $prefix)) {
                $name = substr($name, strlen($prefix));
            }

            // The ledger is written by migrate itself. Its rows are not data an
            // operator can lose, so it neither proves "existing tables" here nor
            // counts as live data in the row probe below — without this the
            // destructive option would be withheld from every database that has
            // ever been migrated, which is the whole case it exists for.
            if ($name === '' || $name === 'migrations') {
                continue;
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * Why the `users` table already on this connection cannot host the kit's
     * schema, or null when it can — and null, too, whenever the question cannot
     * be answered.
     *
     * The kit keys `users` on a uuid (`char(36)`), and every kit table that
     * points at a user declares a matching uuid column. A stock Laravel app that
     * ran `php artisan migrate` BEFORE installing the kit has `users` with a
     * `bigIncrements` id — and, worse, has that migration recorded in the ledger
     * under the SAME filename the kit publishes
     * (`0001_01_01_000000_create_users_table.php`). The kit's own uuid version of
     * the file therefore never runs, `users.id` stays `bigint`, and the first
     * foreign key into it dies with SQLSTATE[HY000] 3780 — a message that names
     * two columns and nothing an operator can act on.
     *
     * Fails OPEN, unlike the row probe next door. That probe answers "may I
     * destroy this?", where an unknown must mean no; this one answers "will the
     * additive path work?", where an unknown must not block an install on a
     * question that was never answered. An unreadable schema returns null and
     * `migrate` reports whatever it reports, exactly as it did before this
     * probe existed.
     */
    private function usersTableSchemaConflict(): ?string
    {
        try {
            if (! Schema::hasTable('users')) {
                return null;
            }

            $type = strtolower(Schema::getColumnType('users', 'id'));
        } catch (\Throwable) {
            return null;
        }

        // The string family is what a uuid primary key reports across drivers:
        // MySQL answers `char`, Postgres `uuid`, and SQLite — where the package's
        // own suite runs — collapses char(36) to `varchar`/`string`.
        if (in_array($type, ['uuid', 'char', 'varchar', 'string', 'guid'], true)) {
            return null;
        }

        return sprintf(
            'the existing "users" table has an "id" column of type %s, but the kit\'s schema requires a uuid (char(36)) primary key',
            $type,
        );
    }

    /**
     * Explain a schema conflict at the point the operator still has every option.
     */
    private function renderSchemaConflictNotice(string $conflict): void
    {
        $this->line('  <fg=red;options=bold>Schema conflict: '.$conflict.'.</>');
        $this->line('  <fg=gray>This happens when `php artisan migrate` was run on this app BEFORE installing</>');
        $this->line('  <fg=gray>the kit: stock Laravel\'s users migration is already recorded in the ledger under</>');
        $this->line('  <fg=gray>the same filename the kit publishes, so the kit\'s uuid version never runs.</>');
        $this->line('  <fg=gray>Only a full reset fixes it — drop every table on this connection ("fresh" below</>');
        $this->line('  <fg=gray>when offered, or `php artisan migrate:fresh`), or point the app at an empty database.</>');
    }

    /**
     * The failure text for an additive run that cannot succeed. Surfaced through
     * $stepFailureDetail so it lands in the step failure report next to the
     * `sk:install --resume` line, which IS the right next command once the
     * database has been reset.
     */
    private function schemaConflictFailureDetail(string $conflict): string
    {
        return 'Cannot run pending migrations: '.$conflict.'.'
            .PHP_EOL.'  Reset the database first — `php artisan migrate:fresh` on this connection, or'
            .PHP_EOL.'  point the app at an empty one. Nothing else clears the bigint `users.id`.';
    }

    /**
     * Why the destructive "fresh" option must not be offered, or null when it may be.
     *
     * The environment NAME is the weakest of these signals — an operator who
     * never set APP_ENV is not thereby running a throwaway database — so it is
     * no longer the only one. A session that cannot prompt, a non-debug (i.e.
     * deployed) application, and a connection whose tables demonstrably hold
     * rows each withhold the option on their own.
     *
     * The row probe fails CLOSED: a table that cannot be read — permission-limited,
     * a view the credentials cannot select from, dropped mid-probe — counts as
     * holding live data, never as empty.
     *
     * Every branch below blocks equally; their order only decides which cause is
     * printed when several hold at once, and "your APP_ENV says production" is
     * more actionable than "there is no TTY".
     *
     * On a first install only APP_ENV and the prompt check apply: the rows a
     * brand-new app already carries are stock Laravel's, and the typed
     * confirmation names the database before anything is dropped.
     *
     * @param  list<string>  $appTables
     */
    private function destructiveMigrationBlockReason(array $appTables, bool $isFirstInstall = false): ?string
    {
        if ($this->isProductionLikeEnvironment()) {
            return sprintf('APP_ENV is "%s"', (string) app()->environment());
        }

        if ($isFirstInstall) {
            return $this->canPrompt()
                ? null
                : 'this session cannot prompt for confirmation (--no-interaction, CI, or no TTY)';
        }

        if (! (bool) config('app.debug')) {
            return 'APP_DEBUG is off, so this is treated as a deployed environment';
        }

        if (! $this->canPrompt()) {
            return 'this session cannot prompt for confirmation (--no-interaction, CI, or no TTY)';
        }

        foreach ($appTables as $table) {
            try {
                $populated = DB::table($table)->exists();
            } catch (\Throwable) {
                return sprintf(
                    'the existing table "%s" could not be read, so it is treated as holding live data',
                    $table,
                );
            }

            if ($populated) {
                return sprintf('the existing table "%s" already holds rows', $table);
            }
        }

        return null;
    }

    /**
     * Take an explicitly TYPED confirmation before dropping every table.
     *
     * A yes/no confirm is one keystroke from the wrong answer and reads exactly
     * like the half-dozen other confirms this install asks. Dropping every table
     * is not that kind of decision, so the operator has to reproduce a string
     * that names what is about to be destroyed.
     */
    private function confirmDestructiveReset(): bool
    {
        // No human, no confirmation — and therefore no reset. Reached only
        // defensively; chooseMigrationStrategy() already returned 'migrate'.
        if (! $this->canPrompt()) {
            return false;
        }

        $database = $this->currentDatabaseName();

        $this->newLine();
        $this->components->warn('migrate:fresh DROPS EVERY TABLE on this connection. There is no undo.');
        $this->line(sprintf(
            '  <fg=gray>Connection: %s · Database: %s</>',
            (string) config('database.default'),
            $database !== '' ? $database : 'unknown',
        ));

        $typed = (string) text(
            label: $database !== ''
                ? sprintf('Type the database name (%s) or the word "fresh" to confirm', $database)
                : 'Type the word "fresh" to confirm',
            placeholder: $database !== '' ? $database : 'fresh',
        );

        return $this->destructiveResetConfirmationMatches($typed);
    }

    /**
     * Whether a typed confirmation authorises the reset.
     *
     * Surrounding whitespace is forgiven (a pasted database name carries it);
     * nothing else is. Every reflex answer — an empty line, 'y', 'yes' — is
     * rejected, and so is the empty string a non-interactive prompt fallback
     * would hand back.
     */
    private function destructiveResetConfirmationMatches(string $typed): bool
    {
        $typed = trim($typed);

        if ($typed === '') {
            return false;
        }

        if (strtolower($typed) === 'fresh') {
            return true;
        }

        $database = $this->currentDatabaseName();

        return $database !== '' && $typed === $database;
    }

    /**
     * The database name behind the default connection.
     *
     * Answers '' when the connection carries no plain-string database name (a
     * DSN-configured or unset connection), in which case the literal word
     * 'fresh' is the only confirmation the operator can type.
     */
    private function currentDatabaseName(): string
    {
        $connection = (string) config('database.default');
        $database = config("database.connections.{$connection}.database");

        return is_string($database) ? trim($database) : '';
    }

    /**
     * Whether the current environment looks like production.
     *
     * One signal among several for the destructive migration branch — see
     * destructiveMigrationBlockReason(), which also weighs APP_DEBUG and whether
     * the connection actually holds rows.
     *
     * Matches 'prod'/'production' as a case-insensitive substring so 'prod',
     * 'production', 'prod-eu', 'my-prod' all trip the guard — mirrors the
     * stubbed site:install command's blocklist philosophy.
     */
    private function isProductionLikeEnvironment(): bool
    {
        $environment = strtolower((string) app()->environment());

        foreach (['prod', 'production'] as $keyword) {
            if (str_contains($environment, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Discover and run seeders from the seeders directory.
     */
    private function runSeeders(): void
    {
        // Reload config files that were published during install
        // (Laravel booted before these files existed, so they're not in the config repository)
        $this->reloadPublishedConfigs();

        $seederPath = database_path('seeders');
        $files = glob($seederPath.'/_*.php');
        sort($files);

        foreach ($files as $file) {
            $className = pathinfo($file, PATHINFO_FILENAME);
            $displayName = preg_replace('/^_\d+_/', '', $className);
            $fqcn = 'Database\\Seeders\\'.$className;

            if (! class_exists($fqcn)) {
                require_once $file;
            }

            if (! class_exists($fqcn)) {
                $this->components->warn("Class [{$fqcn}] not found — skipping.");

                continue;
            }

            $this->step("Seeding: {$displayName}", function () use ($fqcn) {
                return $this->runArtisan('db:seed', [
                    '--class' => $fqcn,
                    '--force' => true,
                ]);
            });
        }
    }

    /**
     * Reload config files that were published during install.
     * Laravel was already booted before these files existed, so they need to be loaded manually.
     */
    private function reloadPublishedConfigs(): void
    {
        $configPath = config_path();

        foreach ($this->files->files($configPath) as $file) {
            $key = pathinfo($file, PATHINFO_FILENAME);

            if (config($key) === null) {
                config([$key => require $file]);
            }
        }
    }

    /**
     * Create the admin user.
     *
     * When the session can actually prompt (interactive TTY), every field
     * (first/last name, email, password) is required and prompted with NO
     * pre-filled default — the password is masked and confirmed by re-entry.
     * When it cannot prompt (--no-interaction, or any TTY-less session such as
     * CI / Herd / piped stdin / site:install automation), there is no human to
     * prompt, so a fixed email + a freshly generated random password are used
     * so the flow still produces a working admin instead of crashing on a
     * required prompt. The generated password is printed once at the end.
     */
    private function createAdminUser(): void
    {
        $firstName = 'Admin';
        $lastName = 'User';
        $email = 'admin@lvntr.dev';
        // A fresh random password every run — a fixed fallback would be a known,
        // guessable credential in every non-interactive (CI/automation) install.
        $password = Str::password(16);
        $usedDefaults = true;

        if ($this->canPrompt()) {
            $usedDefaults = false;

            $firstName = text('Admin first name:', required: true);
            $lastName = text('Admin last name:', required: true);

            $email = text(
                label: 'Admin email:',
                required: true,
                validate: fn (string $value): ?string => filter_var($value, FILTER_VALIDATE_EMAIL)
                    ? null
                    : 'Enter a valid email address.',
            );

            // A mismatch re-asks BOTH fields: validating the confirmation against
            // the first entry trapped an operator who mistyped the first one.
            while (true) {
                $password = password(
                    label: 'Admin password:',
                    required: true,
                    validate: fn (string $value): ?string => strlen($value) >= 8
                        ? null
                        : 'Password must be at least 8 characters.',
                );

                if (password(label: 'Confirm admin password:', required: true) === $password) {
                    break;
                }

                $this->components->error('Passwords do not match. Enter both again.');
            }
        }

        // Use DB::table directly because the User model loaded in memory
        // is the default Laravel model, not the published stub model.
        $this->step("Creating admin user ({$email})", function () use ($firstName, $lastName, $email, $password) {
            $id = (string) Str::uuid();

            DB::table('users')->insert([
                'id' => $id,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'password' => Hash::make($password),
                'status' => 'active',
                'email_verified_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Assign system_admin role if roles table exists
            if (Schema::hasTable('roles') && Schema::hasTable('model_has_roles')) {
                $role = DB::table('roles')->where('name', 'system_admin')->first();
                if ($role) {
                    DB::table('model_has_roles')->insert([
                        'role_id' => $role->id,
                        'model_type' => 'App\\Models\\User',
                        'model_id' => $id,
                    ]);
                }
            }
        });

        $this->newLine();
        $this->components->twoColumnDetail('<fg=green>Admin Email</>', $email);

        // Never echo a password the operator typed into their terminal. Only the
        // freshly generated --no-interaction fallback password is surfaced, because
        // automation has no other way to learn the generated credentials.
        $this->components->twoColumnDetail(
            '<fg=green>Admin Password</>',
            $usedDefaults ? $password : '<fg=gray>(girdiğiniz şifre)</>',
        );
    }
}
