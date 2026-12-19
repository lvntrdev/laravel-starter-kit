<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\Install;

use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Lvntr\StarterKit\Support\DocsLink;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter;

/**
 * Format-preserving edits of the application's config/*.php files and composer.json.
 *
 * Part of {@see InstallCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait InjectsApplicationConfig
{
    /**
     * Inject required config keys into config/app.php if not already present.
     */
    private function injectAppConfig(): void
    {
        $configPath = config_path('app.php');

        if (! $this->files->exists($configPath)) {
            return;
        }

        $this->modifyPhpFileAst($configPath, function (array $stmts): bool {
            $array = $this->findConfigRootArray($stmts);

            if ($array === null) {
                return false;
            }

            // Idempotent — skip if already injected.
            if ($this->configArrayHasKey($array, 'available_languages')) {
                return false;
            }

            $array->items[] = new Node\ArrayItem(
                $this->envCallNode('APP_DISPLAY_TIMEZONE', 'UTC'),
                new Node\Scalar\String_('display_timezone'),
            );

            $array->items[] = new Node\ArrayItem(
                new Node\Expr\Array_([
                    new Node\ArrayItem(new Node\Scalar\String_('English'), new Node\Scalar\String_('en')),
                    new Node\ArrayItem(new Node\Scalar\String_('Türkçe'), new Node\Scalar\String_('tr')),
                ]),
                new Node\Scalar\String_('available_languages'),
            );

            $array->items[] = new Node\ArrayItem(
                new Node\Expr\Array_([
                    new Node\ArrayItem(new Node\Scalar\String_('English'), new Node\Scalar\String_('en')),
                ]),
                new Node\Scalar\String_('languages'),
            );

            return true;
        });

        // Also set in runtime config so seeders can use it immediately.
        config([
            'app.display_timezone' => env('APP_DISPLAY_TIMEZONE', 'UTC'),
            'app.available_languages' => ['en' => 'English', 'tr' => 'Türkçe'],
            'app.languages' => ['en' => 'English'],
        ]);
    }

    /**
     * Pin existing MySQL and MariaDB connection definitions to UTC.
     */
    private function injectDatabaseTimezoneConfig(): void
    {
        $configPath = config_path('database.php');

        if (! $this->files->exists($configPath)) {
            $this->components->warn('Could not find config/database.php — automatic database timezone edit skipped.');

            return;
        }

        // sk:install is also the documented recovery path on an existing project, so it can meet
        // a populated database whose session is not UTC. Pinning it there shifts every stored
        // application-written TIMESTAMP in the UI, which is sk:upgrade's consent-gated territory.
        if ($this->databaseHoldsOffsetTimestamps()) {
            $this->components->warn('This database already holds data on a non-UTC session — database timezone pin skipped.');
            $this->line('    Pinning it here would shift how existing timestamps render.');
            $this->line('    Run <fg=cyan>php artisan sk:upgrade</> and follow the one-time conversion guide in <fg=cyan>'.DocsLink::to('timezone.md').'</>.');

            return;
        }

        $results = $this->rewriteDatabaseTimezoneConfig($configPath);

        if ($results === null) {
            $this->components->warn("Could not locate the connections array in config/database.php — add 'timezone' => '+00:00' to the mysql/mariadb connections manually.");

            return;
        }

        foreach ($results as $connection => $result) {
            if ($result === 'changed') {
                config()->set("database.connections.{$connection}.timezone", '+00:00');
                DB::purge($connection);
            }

            $message = match ($result) {
                'changed' => "{$connection}: timezone pinned to +00:00.",
                'existing' => "{$connection}: existing timezone left unchanged.",
                'unreadable' => "{$connection}: connections array is not a literal; add 'timezone' => '+00:00' manually.",
                default => "{$connection}: connection not found; skipped.",
            };

            $this->line('    <fg=gray>config/database.php: '.$message.'</>');
        }
    }

    /**
     * Report whether the default connection already holds rows written through a non-UTC session.
     *
     * An unreachable or unreadable database answers false: a fresh install must not be blocked by
     * a database that is not up yet, and there is no stored data to protect in that case.
     */
    private function databaseHoldsOffsetTimestamps(): bool
    {
        $defaultConnection = (string) config('database.default');
        $driver = strtolower((string) config("database.connections.{$defaultConnection}.driver"));

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return false;
        }

        try {
            $connection = DB::connection($defaultConnection);
            $timezone = $connection->selectOne('SELECT @@session.time_zone AS time_zone');
            $sessionTimezone = (string) (is_array($timezone)
                ? ($timezone['time_zone'] ?? 'unknown')
                : ($timezone->time_zone ?? 'unknown'));

            if (in_array($sessionTimezone, ['+00:00', 'UTC'], true)) {
                return false;
            }

            return $connection->getSchemaBuilder()->hasTable('users')
                && $connection->table('users')->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Add the UTC timezone literal to supported database connection arrays.
     *
     * @return array{mysql: 'changed'|'existing'|'missing'|'unreadable', mariadb: 'changed'|'existing'|'missing'|'unreadable'}|null
     */
    private function rewriteDatabaseTimezoneConfig(string $configPath): ?array
    {
        $results = ['mysql' => 'missing', 'mariadb' => 'missing'];
        $inspected = false;

        $this->modifyPhpFileAst($configPath, function (array $stmts) use (&$results, &$inspected): bool {
            $root = $this->findConfigRootArray($stmts);

            if ($root === null) {
                return false;
            }

            $inspected = true;
            $connections = $this->findArrayItem($root, 'connections');

            if ($connections !== null && ! $connections->value instanceof Node\Expr\Array_) {
                // The key is there but is built dynamically (variable, spread, function call) —
                // report it as unreadable rather than as an absent connection.
                $results = array_fill_keys(array_keys($results), 'unreadable');

                return false;
            }

            if (! $connections?->value instanceof Node\Expr\Array_) {
                return false;
            }

            $changed = false;

            foreach (array_keys($results) as $connection) {
                $connectionItem = $this->findArrayItem($connections->value, $connection);

                if (! $connectionItem?->value instanceof Node\Expr\Array_) {
                    continue;
                }

                if ($this->configArrayHasKey($connectionItem->value, 'timezone')) {
                    $results[$connection] = 'existing';

                    continue;
                }

                $connectionItem->value->items[] = new Node\ArrayItem(
                    new Node\Scalar\String_('+00:00'),
                    new Node\Scalar\String_('timezone'),
                );
                $results[$connection] = 'changed';
                $changed = true;
            }

            return $changed;
        });

        return $inspected ? $results : null;
    }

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
        $disks = ['do' => 'DO_SPACES', 'hetzner' => 'HETZNER_S3', 'r2' => 'R2'];
        // R2 has no regions; the S3 client still needs one and R2 expects `auto`.
        $regionDefaults = ['r2' => 'auto'];

        $this->modifyPhpFileAst($configPath, function (array $stmts) use ($disks, $regionDefaults): bool {
            $root = $this->findConfigRootArray($stmts);

            if ($root === null) {
                return false;
            }

            $disksItem = $this->findArrayItem($root, 'disks');

            if ($disksItem === null || ! $disksItem->value instanceof Node\Expr\Array_) {
                return false;
            }

            $changed = false;

            foreach ($disks as $name => $env) {
                // Idempotent — skip a disk that is already present.
                if ($this->configArrayHasKey($disksItem->value, $name)) {
                    continue;
                }

                $disksItem->value->items[] = new Node\ArrayItem(
                    new Node\Expr\Array_([
                        new Node\ArrayItem(new Node\Scalar\String_('s3'), new Node\Scalar\String_('driver')),
                        new Node\ArrayItem($this->envCallNode("{$env}_KEY"), new Node\Scalar\String_('key')),
                        new Node\ArrayItem($this->envCallNode("{$env}_SECRET"), new Node\Scalar\String_('secret')),
                        new Node\ArrayItem($this->envCallNode("{$env}_REGION", $regionDefaults[$name] ?? null), new Node\Scalar\String_('region')),
                        new Node\ArrayItem($this->envCallNode("{$env}_BUCKET"), new Node\Scalar\String_('bucket')),
                        new Node\ArrayItem($this->envCallNode("{$env}_ENDPOINT"), new Node\Scalar\String_('endpoint')),
                        new Node\ArrayItem($this->envCallNode("{$env}_URL"), new Node\Scalar\String_('url')),
                        new Node\ArrayItem(new Node\Scalar\String_('private'), new Node\Scalar\String_('visibility')),
                        new Node\ArrayItem(new Node\Expr\ConstFetch(new Node\Name('false')), new Node\Scalar\String_('throw')),
                        new Node\ArrayItem(new Node\Expr\ConstFetch(new Node\Name('false')), new Node\Scalar\String_('report')),
                    ]),
                    new Node\Scalar\String_($name),
                );

                $changed = true;
            }

            return $changed;
        });

        // Also set in runtime config so they're available immediately.
        foreach ($disks as $name => $env) {
            config([
                "filesystems.disks.{$name}" => [
                    'driver' => 's3',
                    'key' => env("{$env}_KEY"),
                    'secret' => env("{$env}_SECRET"),
                    'region' => env("{$env}_REGION", $regionDefaults[$name] ?? null),
                    'bucket' => env("{$env}_BUCKET"),
                    'endpoint' => env("{$env}_ENDPOINT"),
                    'url' => env("{$env}_URL"),
                    'visibility' => 'private',
                    'throw' => false,
                    'report' => false,
                ],
            ]);
        }
    }

    /**
     * Inject a `turnstile` block into config/services.php if not already present.
     *
     * The kit reads `services.turnstile.*` (enabled / site_key / secret_key /
     * verify_url) from the CAPTCHA middleware, the Fortify ValidateTurnstile
     * action, and the TurnstileRule. Laravel's stock services.php has no such
     * block, so without this the TURNSTILE_* env vars are silently ignored.
     */
    private function injectServicesConfig(): void
    {
        $configPath = config_path('services.php');

        if (! $this->files->exists($configPath)) {
            return;
        }

        $this->modifyPhpFileAst($configPath, function (array $stmts): bool {
            $root = $this->findConfigRootArray($stmts);

            if ($root === null) {
                return false;
            }

            // Idempotent — skip if the 'turnstile' block is already present.
            if ($this->configArrayHasKey($root, 'turnstile')) {
                return false;
            }

            $root->items[] = new Node\ArrayItem(
                new Node\Expr\Array_([
                    new Node\ArrayItem(
                        new Node\Expr\FuncCall(new Node\Name('env'), [
                            new Node\Arg(new Node\Scalar\String_('TURNSTILE_ENABLED')),
                            new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('false'))),
                        ]),
                        new Node\Scalar\String_('enabled'),
                    ),
                    new Node\ArrayItem($this->envCallNode('TURNSTILE_SITE_KEY'), new Node\Scalar\String_('site_key')),
                    new Node\ArrayItem($this->envCallNode('TURNSTILE_SECRET_KEY'), new Node\Scalar\String_('secret_key')),
                    new Node\ArrayItem(
                        $this->envCallNode('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
                        new Node\Scalar\String_('verify_url'),
                    ),
                ]),
                new Node\Scalar\String_('turnstile'),
            );

            return true;
        });

        // Also set in runtime config so it's available immediately.
        config([
            'services.turnstile' => [
                'enabled' => (bool) env('TURNSTILE_ENABLED', false),
                'site_key' => env('TURNSTILE_SITE_KEY'),
                'secret_key' => env('TURNSTILE_SECRET_KEY'),
                'verify_url' => env('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
            ],
        ]);
    }

    /**
     * Add `app/Helpers/custom.php` to composer.json `autoload.files` so users
     * can register their own global helpers. Idempotent — skips if already
     * present, also rewrites the legacy `app/helpers.php` entry.
     */
    private function injectHelpersAutoload(): void
    {
        $path = base_path('composer.json');

        if (! $this->files->exists($path)) {
            return;
        }

        $data = json_decode($this->files->get($path), true);

        if (! is_array($data)) {
            return;
        }

        $files = $data['autoload']['files'] ?? [];
        $hasLegacy = in_array('app/helpers.php', $files, true);
        $hasCustom = in_array('app/Helpers/custom.php', $files, true);

        if (! $hasLegacy && $hasCustom) {
            return;
        }

        $files = array_values(array_filter($files, fn ($entry) => $entry !== 'app/helpers.php'));

        if (! $hasCustom) {
            $files[] = 'app/Helpers/custom.php';
        }

        $data['autoload']['files'] = array_values(array_unique($files));

        $this->files->put(
            $path,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );

        // Dosya yoksa minimal stub oluştur — composer dump-autoload'dan ÖNCE
        // çalıştığı için eksik dosya her artisan çağrısını kırar.
        $helpersPath = base_path('app/Helpers/custom.php');
        if (! $this->files->exists($helpersPath)) {
            $this->files->makeDirectory(dirname($helpersPath), 0755, true, true);
            $this->files->put($helpersPath, "<?php\n");
        }
    }

    /**
     * Parse a PHP file, invoke the mutator with the clone-traversed statement
     * list, and write the file back with format-preserving pretty printing
     * only when the mutator reports a change.
     *
     * @param  callable(array<Stmt>): bool  $mutator
     */
    private function modifyPhpFileAst(string $path, callable $mutator): bool
    {
        if (! $this->files->exists($path)) {
            return false;
        }

        $code = $this->files->get($path);

        $parser = (new ParserFactory)->createForHostVersion();

        try {
            $oldStmts = $parser->parse($code);
        } catch (Error $e) {
            $this->components->warn('Could not parse '.$this->relativePath($path).' — automatic edit skipped. ('.$e->getMessage().')');

            return false;
        }

        if ($oldStmts === null) {
            $this->components->warn('Could not parse '.$this->relativePath($path).' — automatic edit skipped.');

            return false;
        }

        $oldTokens = $parser->getTokens();

        $traverser = new NodeTraverser(new CloningVisitor);
        /** @var array<Stmt> $newStmts */
        $newStmts = $traverser->traverse($oldStmts);

        if (! $mutator($newStmts)) {
            return false;
        }

        $printer = new PrettyPrinter\Standard;
        $newCode = $printer->printFormatPreserving($newStmts, $oldStmts, $oldTokens);

        $this->files->put($path, $newCode);

        return true;
    }

    /**
     * Locate the top-level `return [...]` array used by Laravel config files.
     *
     * @param  array<Stmt>  $stmts
     */
    private function findConfigRootArray(array $stmts): ?Node\Expr\Array_
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Return_ && $stmt->expr instanceof Node\Expr\Array_) {
                return $stmt->expr;
            }
        }

        return null;
    }

    /**
     * Check if an Array_ node already contains the given string key.
     */
    private function configArrayHasKey(Node\Expr\Array_ $array, string $key): bool
    {
        return $this->findArrayItem($array, $key) !== null;
    }

    /**
     * Find an ArrayItem by its string key, or null when absent.
     */
    private function findArrayItem(Node\Expr\Array_ $array, string $key): ?Node\ArrayItem
    {
        foreach ($array->items as $item) {
            if ($item instanceof Node\ArrayItem
                && $item->key instanceof Node\Scalar\String_
                && $item->key->value === $key
            ) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Build an `env('KEY')` or `env('KEY', 'default')` call expression.
     */
    private function envCallNode(string $key, ?string $default = null): Node\Expr\FuncCall
    {
        $args = [new Node\Arg(new Node\Scalar\String_($key))];

        if ($default !== null) {
            $args[] = new Node\Arg(new Node\Scalar\String_($default));
        }

        return new Node\Expr\FuncCall(new Node\Name('env'), $args);
    }
}
