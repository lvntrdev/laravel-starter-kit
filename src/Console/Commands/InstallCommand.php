<?php

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Lvntr\StarterKit\Console\Commands\Concerns\ChecksStepResults;
use Lvntr\StarterKit\Console\Commands\Concerns\ComparesPublishedStubs;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\ConfiguresEnvironment;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\DetectsExistingApplication;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\InjectsApplicationConfig;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\InjectsBootstrap;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\InstallsModules;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\MaintainsHashRegistry;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\PreparesDatabase;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\PublishesScaffolding;
use Lvntr\StarterKit\Console\Commands\Concerns\Install\TracksInstallProgress;
use Lvntr\StarterKit\Console\Commands\Concerns\MirrorsAiSkills;
use Lvntr\StarterKit\Console\Commands\Concerns\RefusesPackageSourceTree;
use Lvntr\StarterKit\Console\Commands\Concerns\WritesFilesAtomically;
use Lvntr\StarterKit\Console\Support\RecipeRegistry;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Support\Encryption\DataEncrypterFactory;
use Lvntr\StarterKit\Support\KitDependencies;
use Lvntr\StarterKit\Support\KitVersion;

use function Laravel\Prompts\confirm;

class InstallCommand extends Command
{
    use ChecksStepResults;
    use ComparesPublishedStubs;
    use ConfiguresEnvironment;
    use DetectsExistingApplication;
    use InjectsApplicationConfig;
    use InjectsBootstrap;
    use InstallsModules;
    use MaintainsHashRegistry;
    use MirrorsAiSkills;
    use PreparesDatabase;
    use PublishesScaffolding;
    use RefusesPackageSourceTree;
    use TracksInstallProgress;
    use WritesFilesAtomically;

    protected $signature = 'sk:install
        {--force : Overwrite existing files, and bypass the already-installed safety stop}
        {--adopt : Rebuild storage/starter-kit/hashes.json from the shipped stubs for an app that is already installed — copies no file, runs no migration, touches no .env}
        {--dry-run : Print what would be written and exit without writing anything}
        {--without-ai-skill : Skip .claude/skills/ and .codex/skills/ AI skill files}
        {--without-eject : Keep User/Role runtime in vendor (skip default domain eject)}
        {--modules=* : Optional packages (telescope, pulse, horizon, sentry, reverb, backup, socialite) — left empty, prompted interactively in a TTY, skipped when non-interactive}
        {--resume : Resume a previously interrupted install, skipping already-completed steps}';

    protected $description = 'Install the Lvntr Starter Kit application skeleton (v13.5.0+: package runtime runs from vendor; User + Role are ejected into app/Domain on first install)';

    /**
     * Domains ejected into app/Domain automatically on the FIRST install so the
     * consumer owns the code they edit most. Each name MUST match a key of
     * EjectCommand::DOMAIN_MANIFEST verbatim. User↔Role have no cross-domain
     * references (only their own namespace + the never-ejected Domain\Shared and
     * app-owned classes), so ejecting both leaves no stale vendor link behind.
     *
     * @var list<string>
     */
    private const DEFAULT_EJECT_DOMAINS = ['User', 'Role'];

    /**
     * Composer package name, matched against the consumer's composer.lock as one
     * half of an already-installed marker. See detectComposerLockMarkers().
     */
    private const PACKAGE_NAME = 'lvntr/laravel-starter-kit';

    /**
     * Label of the optional-module step. A constant because it is read twice —
     * once to ask the checkpoint whether the step already finished (so a
     * `--resume` does not re-prompt for a selection it already installed), and
     * once by step() itself. Two literals that must match are a bug waiting.
     */
    private const RECIPE_STEP_LABEL = 'Installing optional modules';

    /**
     * Files that ONLY this kit publishes. A stock Laravel application — the
     * shape `laravel new` and `composer create-project` produce — has none of
     * them, so finding one means sk:install has already run here.
     *
     * Deliberately narrow: never app/Models/User.php, never a framework config
     * file. A marker that a fresh project could legitimately own would block
     * the install it exists to protect.
     *
     * @var list<string>
     */
    private const EXISTING_APP_FILE_MARKERS = [
        'app/Providers/DomainServiceProvider.php',
        'config/permission-resources.php',
    ];

    /**
     * Directories only this kit publishes. Same rule as the file markers, plus
     * one more: the directory must actually CONTAIN something. An empty
     * leftover directory carries no work worth protecting and would be a pure
     * false positive.
     *
     * @var list<string>
     */
    private const EXISTING_APP_DIRECTORY_MARKERS = [
        'app/Http/Controllers/Admin',
        // Lowercase `pages` — that is what the stub tree ships. The uppercase
        // spelling this used to carry never matched on a case-sensitive
        // filesystem (macOS masked it), so the marker was dead in production.
        'resources/js/pages/Admin',
    ];

    /**
     * Tables the kit's own migrations create. Their presence in a reachable
     * schema is evidence the kit has been installed and migrated here, which
     * survives a wiped storage/ directory and a fresh clone alike.
     *
     * `permissions` is Spatie's rather than the kit's own, so it can in
     * principle belong to a non-kit application that is installing the kit for
     * the first time. It stays in the list because the stop is recoverable and
     * names the exact table it tripped on — an operator reads one line and
     * decides. Silently ignoring it would trade a recoverable stop for an
     * unrecoverable overwrite.
     *
     * @var list<string>
     */
    private const KIT_SCHEMA_TABLES = [
        'settings',
        // `file_folders`, not `file_manager_folders` — the latter is not a table
        // this kit has ever created, so it could never match. See
        // database/migrations/2026_04_13_100100_create_file_folders_table.php.
        'file_folders',
        'permissions',
    ];

    /**
     * Keys the kit seeds ONLY into a brand-new .env, never into an existing one.
     *
     * mergeMissingEnvKeys() exists to hand an installed app the new settings a kit
     * release added, which is right for a knob whose value is a preference. It
     * is wrong for a knob that decides whether a request is authorized: an app
     * that has been running for two years would silently acquire a stricter
     * gate from a command it ran for an unrelated reason, which is exactly the
     * "an upgrade must not change who gets a 403" guarantee the kit sells.
     *
     * A key listed here therefore reaches a fresh install and no one else. It
     * used to get there because a first install copied .env.example over the
     * file; now that an existing .env is never overwritten, the same keys are
     * seeded by the merge under the $isFirstInstall flag, and only where the
     * key is absent — an operator who already set one keeps their value. An
     * existing app opts in by writing the line itself — see docs/UPGRADE.md.
     *
     * The two DATA_ENCRYPTION_* keys are here for the same reason in a harsher
     * currency. Merging a BLANK DATA_ENCRYPTION_KEY line would be inert, but
     * merging the pair hands an installed app a placeholder that reads as
     * "adoption is configured" while nothing has been rekeyed, and it puts an
     * empty DATA_ENCRYPTION_PREVIOUS_KEYS next to it — the exact line whose
     * clearing is the one irreversible operator action in this feature. An
     * existing app adopts a dedicated key through `php artisan encryption:key`,
     * which preserves the current key in the previous-key list first; it never
     * arrives as a side effect of re-running the installer. See
     * docs/encryption.md and docs/server-migration-runbook.md.
     *
     * STARTER_KIT_CSP_NONCE is the same shape one layer down the stack: it
     * swaps script-src `'unsafe-inline'` for a per-request nonce, and a browser
     * stops honouring `'unsafe-inline'` the instant a nonce appears. A fresh
     * project is safe because the `app.blade.php` published beside this .env
     * carries `nonce="{{ Vite::cspNonce() }}"` on the kit's one inline script.
     * An app that published its Blade before that attribute existed would lose
     * the theme script with no error anywhere, so the key must never arrive by
     * merge — it opts in after adding the attribute.
     *
     * STARTER_KIT_LOG_MASKING discards data for good: a masked value cannot be
     * recovered from the log, so an app with an audit trail decides for itself.
     *
     * @var list<string>
     */
    private const FIRST_INSTALL_ONLY_ENV_KEYS = [
        'STARTER_KIT_ALLOW_UNRESOLVED_ROUTES',
        'STARTER_KIT_CSP_NONCE',
        'STARTER_KIT_LOG_MASKING',
        DataEncrypterFactory::PRIMARY_ENV_KEY,
        DataEncrypterFactory::PREVIOUS_ENV_KEY,
    ];

    private Filesystem $files;

    /**
     * --dry-run. Every write this command performs is behind a guard on this
     * flag: the publish loop copies nothing, the checkpoint is not persisted,
     * and the run returns before .env / migrations / seeders / npm are reached.
     * A dry run that mutated anything would be worse than no dry run at all.
     */
    private bool $dryRun = false;

    /** @var list<string> */
    private array $published = [];

    /** @var list<string> */
    private array $skipped = [];

    /**
     * Files whose on-disk copy differs from what the kit recorded shipping, so
     * the publish loop left the consumer's version alone. Reported as its own
     * group at the end of the run: an operator who is not told which files were
     * withheld has no way to notice that their re-install did nothing for them.
     *
     * @var list<string>
     */
    private array $preserved = [];

    /**
     * Default domains successfully ejected during this install run. Drives the
     * end-of-install ownership summary; empty when the eject step was skipped
     * (--without-eject or re-install) or every eject failed.
     *
     * @var list<string>
     */
    private array $ejectedDomains = [];

    /**
     * Recipe keys (see RecipeRegistry) whose composer package AND every
     * post-install command succeeded during this run. Drives the closing
     * summary; a recipe whose package installed but whose post-install command
     * failed deliberately stays out, so the summary never claims a module is
     * ready when it is half-wired — the best-effort failure list reports it.
     *
     * @var list<string>
     */
    private array $installedRecipes = [];

    /**
     * Labels of the `step()` calls that have finished successfully. Loaded from
     * the on-disk progress checkpoint at the start of handle() and appended to
     * as each step completes, so an interrupted install can be resumed with
     * `--resume` without redoing finished work.
     *
     * @var list<string>
     */
    private array $completedSteps = [];

    /**
     * Cross-run metadata persisted alongside the completed-step list (currently
     * the original first-install decision, so a resumed run keeps ejecting the
     * default domains it started with instead of re-deciding mid-way).
     *
     * @var array<string, mixed>
     */
    private array $progressMeta = [];

    /**
     * The step currently executing — surfaced in the failure message so the
     * operator knows exactly which step to fix before `sk:install --resume`.
     */
    private ?string $currentStep = null;

    /**
     * Whether a progress checkpoint file already existed when this run started.
     * True means this is a resumed/re-run of a half-finished install, which must
     * NOT take the pristine first-install force-overwrite path.
     */
    private bool $progressExisted = false;

    /**
     * Labels of best-effort steps that failed. These never fail the command (a
     * machine without Node must still be able to install), but they are listed
     * again in the closing summary so the operator knows what to run by hand.
     *
     * @var list<string>
     */
    private array $bestEffortFailures = [];

    /**
     * Set when a step the install cannot substitute for was skipped rather than
     * run — today only the database block (migrations, seeders, permissions)
     * when the connection is unreachable.
     *
     * It is NOT a best-effort failure: those leave a working application minus
     * an optional convenience, whereas this one leaves an app with no schema, no
     * permissions and no admin user. So it withholds the hash registry, keeps
     * the resume checkpoint, and makes the command exit non-zero — a consumer CI
     * that went green here deployed a shell of an application.
     */
    private bool $installIncomplete = false;

    /**
     * Conflicting default files found on a NON-first install and deliberately
     * left on disk. Reported in the closing summary so the operator knows the
     * kit noticed them and chose not to act.
     *
     * @var list<string>
     */
    private array $conflictingFilesKept = [];

    /**
     * Default Laravel files that conflict with Starter Kit stubs.
     *
     * @var list<string>
     */
    private array $conflictingFiles = [
        'vite.config.js',
        'vite.config.mjs',
        'resources/js/app.js',
        'resources/js/bootstrap.js',
        'resources/views/welcome.blade.php',
        'package-lock.json',
    ];

    /**
     * Paths that may be skipped if they already exist (user-customizable on re-install).
     * Everything NOT in this list will always be overwritten, even without --force.
     *
     * v13.6.0: the kit's `sk-*` UI translations are no longer shipped under
     * stubs/lang — they are vendor-resident (resources/lang/{en,tr}/sk-*.php) and
     * resolved namespace-less at runtime, so publishDirectory never copies them.
     * `lang/` is still preservable because stubs/lang/{en,tr}/validation.php (the
     * consumer-owned framework-default override stub) DOES still ship and must be
     * kept when the consumer has customized it on re-install.
     *
     * @var list<string>
     */
    private array $preservablePaths = [
        'lang/',
    ];

    /**
     * The full .gitignore ignore set, grouped by category.
     *
     * On install these are MERGED into the consumer's existing .gitignore:
     * missing lines are appended under their category header, and lines the
     * project already has (Laravel defaults or user-added) are left untouched.
     *
     * @var array<string, list<string>>
     */
    private array $gitignoreGroups = [
        'OS / Editör' => [
            '.DS_Store',
            'Thumbs.db',
            '.phpactor.json',
            '/.codex',
            '/.cursor/',
            '/.idea',
            '/.nova',
            '/.vscode',
            '/.zed',
        ],
        'Env / Secret' => [
            '.env',
            '.env.*',
            '!.env.example',
            '/auth.json',
            '/storage/*.key',
        ],
        'Bağımlılıklar' => [
            '/node_modules',
            '/vendor',
        ],
        'Log / Cache' => [
            '*.log',
            '.phpunit.result.cache',
            '/.phpunit.cache',
            '/storage/pail',
        ],
        'Laravel build / public' => [
            '/public/build',
            '/public/hot',
            '/public/storage',
            '/public/fonts-manifest.dev.json',
            '_ide_helper.php',
            'Homestead.json',
            'Homestead.yaml',
        ],
        'Starter Kit runtime state (üretilen hash manifesti, ~2MB)' => [
            '/storage/starter-kit/',
        ],
        'Claude Code yerel ayarları' => [
            '.claude/settings.local.json',
        ],
        'Laravel Wayfinder üretimi (actions / routes / helpers)' => [
            '/resources/js/wayfinder/',
            '/resources/js/actions/',
            '/resources/js/routes/',
        ],
        'Vite SSR build çıktısı (Inertia)' => [
            '/bootstrap/ssr',
        ],
        'unplugin otomatik üretilen tip tanımları' => [
            '/auto-imports.d.ts',
            '/components.d.ts',
        ],
        'Derlenmiş JSON çeviriler (kök seviye)' => [
            '/lang/*.json',
        ],
        'Üretilen tema manifesti (sk-theme-build resolver çıktısı)' => [
            '/resources/css/theme/_active.css',
            '/resources/css/theme/.sk-active-theme',
        ],
    ];

    /**
     * The filesystem helper is bound here rather than only in handle() so the
     * detection helpers below are callable — and therefore unit-testable — on a
     * freshly constructed command, the way the existing InstallCommand unit
     * tests instantiate it.
     */
    public function __construct()
    {
        parent::__construct();

        $this->files = new Filesystem;
    }

    public function handle(): int
    {
        if (! $this->option('dry-run') && $this->isPackageSourceTree()) {
            return $this->renderPackageSourceTreeStop();
        }

        $this->files = new Filesystem;
        $this->dryRun = (bool) $this->option('dry-run');

        // A mistyped --modules value is caught HERE, before the first byte is
        // written. Left to RecipeRegistry::get(), it would throw from inside the
        // module step — after the whole scaffold was published — and take the
        // run down over a typo the operator could have fixed in a second.
        if (($unknown = $this->unknownRecipeKeys()) !== []) {
            $this->components->error('Unknown --modules value(s): '.implode(', ', $unknown));
            $this->line('  <fg=gray>Available modules: '.implode(', ', array_keys(RecipeRegistry::all())).'</>');
            $this->newLine();

            return self::FAILURE;
        }

        // --adopt is a registry-repair command wearing the installer's name. It
        // shares nothing with the install path except the stub-hash semantics,
        // so it short-circuits ahead of the banner, the preflight and the
        // checkpoint — none of which apply to it.
        if ($this->option('adopt')) {
            return $this->adoptExistingInstall();
        }

        $this->newLine();
        $this->line('  <fg=cyan;options=bold>Lvntr Starter Kit Installer ('.(KitVersion::tag() ?? 'dev').')</>');
        $this->newLine();
        $this->line('  <fg=gray>Package runtime runs from vendor/lvntr/laravel-starter-kit.</>');
        $this->line('  <fg=gray>This command copies the application skeleton (auth, layout,</>');
        $this->line('  <fg=gray>user/role/setting domains, config) to your app directory, and on the</>');
        $this->line('  <fg=gray>first install ejects the User + Role runtime into app/Domain so you own it.</>');
        $this->newLine();
        $this->components->info('Installing Lvntr Starter Kit...');
        $this->newLine();

        // Preflight: surface a too-old / missing Node toolchain up front so the
        // operator is not blindsided at the npm step. Never hard-fails — the
        // frontend step degrades gracefully on its own.
        $this->preflight();

        // Load any checkpoint left by a previous interrupted run BEFORE deciding
        // whether this is a pristine first install.
        $this->progressExisted = $this->files->exists($this->progressFilePath());
        $this->loadProgress();

        if ($this->option('resume') && ! $this->progressExisted) {
            $this->components->warn('No interrupted install found — running a full install.');
            $this->newLine();
        }

        // A checkpoint file alone is NOT "resuming" — stepAlreadyCompleted()
        // (the actual step-skip logic) already requires --resume too, so a
        // checkpoint left by an install that stalled out (e.g. an unreachable
        // database, see installIncomplete below) and was never explicitly
        // resumed would otherwise silently disable both guards below forever,
        // on every ordinary re-run, while still republishing every file from
        // scratch. Both concerns have to agree on what "resuming" means.
        $resuming = $this->progressExisted && (bool) $this->option('resume');

        // Fail-closed. The hash registry was the ONLY thing separating a first
        // install from a re-run, and it lives under the git-ignored storage/
        // tree: a stateless deploy, a wiped storage/, or a fresh clone loses it.
        // The command then classified a fully installed application as a brand
        // new project — force-publishing over every path and taking the
        // first-install-only branches. So when the registry is missing we ask
        // the application itself whether it has been installed, and stop before
        // the first byte is written if the answer is yes.
        //
        // A resume never reaches the check: the markers it would find are this
        // command's OWN half-finished publish, and stopping there would strand
        // the operator in the middle of an install with no way forward.
        $noHashRegistry = $this->isFirstInstall();
        $existingAppMarkers = $noHashRegistry && ! $resuming
            ? $this->detectExistingApp()
            : [];

        if ($existingAppMarkers !== []) {
            if (! $this->option('force')) {
                $this->renderExistingAppStop($existingAppMarkers);

                return self::FAILURE;
            }

            $this->renderForcedOverExistingApp($existingAppMarkers);
        }

        // The hash registry existing (! $noHashRegistry) means this app really
        // was installed before and this is not a resumed run — a genuine
        // re-run, which republishes files. That is a legitimate repair path
        // (a registry-repair is what --adopt is for; a full re-run is for
        // pulling in first-install-only publishing this app never got), but an
        // operator who fat-fingers `sk:install` on a working app should not
        // have it silently start rewriting files. Ask first, unless they
        // already opted in via --force. A --dry-run writes nothing at all
        // (it stops before the first byte, below), so there is nothing to
        // confirm — asking, or refusing under --no-interaction, would block a
        // read-only preview for no reason.
        if (! $noHashRegistry && ! $resuming) {
            if ($this->option('force')) {
                $this->components->warn('--force: skipping the already-installed confirmation.');
                $this->newLine();
            } elseif (! $this->dryRun && ! $this->confirmReinstall()) {
                return self::FAILURE;
            }
        }

        // 1. Publish stubs first so the kit's .env.example, package.json, and
        // scaffolding are in place before any .env / database wiring runs.
        // On a pristine first install (no hash registry AND no partial progress)
        // force-copy so preservable paths like lang/ are populated from stubs.
        // A resumed/re-run install ($progressExisted) must NOT force — the prior
        // attempt already published files the operator may have edited.
        $isFirstInstall = $this->computeFirstInstall(
            $this->progressExisted,
            $this->progressMeta,
            $noHashRegistry,
            $existingAppMarkers !== [],
        );
        $this->progressMeta['first_install'] = $isFirstInstall;
        $this->persistProgress();

        try {
            $this->step('Publishing application scaffolding', function () use ($isFirstInstall) {
                $stubsPath = StarterKitServiceProvider::stubsPath();
                $this->publishDirectory(
                    $stubsPath,
                    base_path(),
                    $this->shouldForceOverwrite($isFirstInstall, $this->progressExisted, (bool) $this->option('force')),
                );
            });

            // --dry-run stops here, before the first byte is written. Everything
            // past this point (.env, database config, migrations, seeders, npm,
            // the hash registry) mutates the application, so a dry run that kept
            // going would not be dry.
            if ($this->dryRun) {
                return $this->renderDryRunPlan();
            }

            // 1b. Merge package.json (stub wins for shared deps, user extras preserved)
            $this->step('Merging package.json', function () {
                $this->mergePackageJson();
            });

            // 1c. Seed .env from the freshly published .env.example so consumers
            // get every kit key without copying by hand, then generate APP_KEY
            // when it is blank. Runs before the database step so DB_* values are
            // written into an already-seeded .env.
            $this->step('Ensuring .env file', function () use ($isFirstInstall) {
                if (! $this->ensureEnvFile($isFirstInstall)) {
                    return false;
                }

                // The dedicated data key is generated HERE, not at the end of
                // the install: step 8 runs the seeders, and _03_SettingSeeder
                // encrypts mail/storage secrets through SettingService. A key
                // created after that leaves those rows written under APP_KEY
                // while .env advertises a dedicated key — the app then looks
                // protected, and the first `key:generate` on a server move
                // destroys exactly the values this feature exists to keep.
                // Guarded and first-install-only, so a re-run is a no-op.
                $this->ensureDataEncryptionKey(base_path('.env'), $isFirstInstall);

                return true;
            });

            // 2. Database configuration (writes DB_* into the now-seeded .env)
            $this->configureDatabaseStep();

            // 2b. No database, no install: migrations, seeders, permissions,
            // the Passport client and the admin user all need the connection.
            // Checked here, before the rest of the scaffold, the optional
            // modules and npm run, so a wrong DB_* value costs seconds.
            $this->requireDatabaseConnection();

            // 3. Remove conflicting default Laravel files — FIRST INSTALL ONLY.
            //
            // On a fresh project these are stock-Laravel leftovers the kit
            // replaces, and deleting them costs nothing. On a re-install or an
            // update they are live project artifacts: package-lock.json pins the
            // consumer's whole dependency tree, vite.config.* carries whatever
            // build config they added, and resources/js/app.js may be their own
            // entry point. Deleting those unconditionally destroyed work the
            // installer had no mandate over, so a non-first run reports them and
            // leaves the decision with the operator.
            $this->step('Removing conflicting default files', function () use ($isFirstInstall) {
                $this->removeConflictingDefaults($isFirstInstall);
            });

            // 3b. Ensure .gitignore entries — merge the kit's ignore set into the
            // project's existing .gitignore without dropping any current lines.
            $this->step('Ensuring .gitignore entries', function () {
                $this->ensureGitignore();
            });

            // 4. Publish config
            $this->step('Publishing configuration', function () {
                // Core starter-kit config
                if (! $this->runArtisan('vendor:publish', [
                    '--tag' => 'starter-kit-config',
                    '--force' => $this->option('force'),
                ])) {
                    return false;
                }

                // FileManager config — vendor runtime reads its defaults from here.
                // Published separately so users can override file-manager.php settings
                // (allowed mime types, max size, model bindings) without touching vendor code.
                if (! $this->runArtisan('vendor:publish', [
                    '--tag' => 'starter-kit-file-manager-config',
                    '--force' => $this->option('force'),
                ])) {
                    return false;
                }

                // api-dock's compiled SPA → public/vendor/api-dock. NOT config:
                // config/api-dock.php arrives with the stub tree in step 1 (the
                // gated `middleware` stack lives there), but the bundle it serves
                // is a vendor asset Composer never places.
                //
                // Only the FIRST install needs this call. api-dock also registers
                // the same directory under Laravel's `laravel-assets` tag, which a
                // stock consumer composer.json republishes with --force on every
                // `post-autoload-dump` — so an upgrade refreshes the bundle by
                // itself and cannot go stale against a newer package.
                //
                // Always --force: an asset directory is vendor output with no user
                // edits to protect, and a half-updated bundle is a broken panel.
                // Unforced, a re-install would keep the previous build's files.
                return $this->runArtisan('vendor:publish', [
                    '--tag' => 'api-dock-assets',
                    '--force' => true,
                ]);
            });

            // 4b. Inject required config keys into config/app.php
            $this->step('Configuring application settings', function () {
                $this->injectAppConfig();
            });

            // 4b-2. Pin MySQL/MariaDB sessions to UTC in config/database.php
            $this->step('Configuring database timezone', function () {
                $this->injectDatabaseTimezoneConfig();
            });

            // 4c. Inject DigitalOcean Spaces disk into config/filesystems.php
            $this->step('Configuring filesystem disks', function () {
                $this->injectFilesystemsConfig();
            });

            // 4c-2. Inject Turnstile keys into config/services.php so the kit's
            // CAPTCHA code (middleware, Fortify action, validation rule) can read
            // services.turnstile.* from the TURNSTILE_* env vars.
            $this->step('Configuring third-party services', function () {
                $this->injectServicesConfig();
            });

            // 4d. Wire starter kit bootstrap hooks into bootstrap/app.php
            $this->step('Configuring bootstrap/app.php', function () {
                $this->injectBootstrapApp();
            });

            // 4f. Register starter kit service providers in bootstrap/providers.php
            $this->step('Registering service providers', function () {
                $this->injectBootstrapProviders();
            });

            // 4g. Register custom helpers autoload entry in composer.json
            $this->step('Registering custom helpers autoload', function () {
                $this->injectHelpersAutoload();
            });

            // 4g'. One-command kit update that cannot forget `-W`: `composer sk-update`
            $this->step('Adding the composer sk-update script', function () {
                KitDependencies::ensureUpdateScript();
            });

            // 4h. Default domain eject (User + Role) on first install only.
            //
            // Ordering rationale:
            //  - AFTER stub publish + provider injection (4f) so DomainServiceProvider
            //    already exists on disk — it is the target the eject injects App-FQCN
            //    Event::listen bindings into.
            //  - BEFORE the autoload regeneration (step 6) so the install's own single
            //    `composer dump-autoload` also picks up the freshly ejected
            //    app/Domain/{User,Role} classes — that is why each eject is invoked with
            //    --skip-autoload (the per-domain dump would be redundant work).
            //  - --no-vue because the Users/Roles Vue pages were already copied by the
            //    stub publish step; eject only needs to relocate the vendor runtime.
            if ($this->shouldEjectDefaultDomains($isFirstInstall)) {
                $this->step('Ejecting default domains (User, Role) to app/Domain', function () {
                    $this->ejectDefaultDomains();
                });
            }

            // 5. Create hash registry directory
            $dir = storage_path('starter-kit');
            if (! $this->files->isDirectory($dir)) {
                $this->files->makeDirectory($dir, 0755, true);
            }

            // 5b. Optional observability modules (Telescope / Pulse / Horizon / Sentry).
            //
            // Ordering is load-bearing: the `composer require` has to happen
            // BEFORE the autoload dump (step 6) and the migration step (step 7),
            // so a recipe package's own migrations are on disk and discovered by
            // the migrate run this install performs — not left for the operator.
            //
            // Best-effort by design: composer needs the network and the module is
            // optional, so a failure warns and the install carries on (same
            // contract as the autoload dump right below).
            //
            // --dry-run never reaches here — it returns at the publish step
            // above; renderDryRunPlan() reports the selection instead of running
            // it. And on a --resume that already completed this step, the
            // selection is not re-asked at all: prompting for a choice that will
            // then be skipped is pure noise.
            $recipes = $this->stepAlreadyCompleted(self::RECIPE_STEP_LABEL, (bool) $this->option('resume'), $this->completedSteps)
                ? []
                : $this->selectedRecipes();

            if ($recipes !== []) {
                $this->step(self::RECIPE_STEP_LABEL, fn (): bool => $this->installRecipes($recipes), mandatory: false);
            }

            // 6. Regenerate autoload so published classes are available for migrations/seeders
            //
            // Best-effort on purpose: composer is not guaranteed to be on PATH of
            // the machine running the install (deploy images routinely drop it),
            // and today's installs survive that. If the dump really was needed,
            // the seeder step right after fails loudly on the missing class.
            $this->step('Regenerating autoload', function () {
                $composer = $this->findComposerBinary();
                $succeeded = $this->runProcessStep([...$composer, 'dump-autoload', '-q'], timeout: 120);

                // Reload the in-process autoloader so newly published classes (e.g. App\Enums\RoleEnum)
                // are discoverable during the seeder step that runs in the same PHP process.
                $this->refreshAutoloader();

                if (! $succeeded) {
                    $this->stepFailureDetail .= PHP_EOL.'  Run `composer dump-autoload` by hand before the seeders.';

                    return false;
                }

                return true;
            }, mandatory: false);

            // 7-9. Database-dependent steps (migrations, seeders, permissions).
            // A soft reachability probe replaces a hard crash when the DB is down:
            // the operator can create/fix the connection and `sk:install --resume`
            // to pick these up without redoing the earlier filesystem steps.
            $databaseReachable = $this->databaseReachable();

            if ($databaseReachable) {
                // 7. Run migrations — no gate: an installed app with no schema
                // is not a valid outcome, so this always runs. The destructive
                // fresh/skip choice inside runMigrations() is untouched — that
                // one is a genuine safety decision, not installer noise.
                $this->runMigrations($isFirstInstall);

                // 8. Run seeders
                $this->runSeeders();

                // 9. Seed permissions (config-driven, vendor runtime reads from permission-resources.php)
                // Deliberately WITHOUT --fresh: the seeder syncs a brand-new role to
                // config either way, while --fresh would also `syncPermissions()` an
                // EXISTING role — wiping permissions an admin customised in the UI on
                // every re-run of the installer. A deliberate reset stays available as
                // `php artisan sk:seed-permissions --fresh`.
                $this->step('Seeding permissions', function () {
                    return $this->runArtisan('sk:seed-permissions');
                });
            } else {
                // Skipping these leaves an application with no schema. The run
                // continues (the remaining filesystem work is still worth
                // doing), but it is now an INCOMPLETE install: no hash registry,
                // no checkpoint clear, and a non-zero exit code at the end.
                $this->installIncomplete = true;

                $this->newLine();
                $this->components->warn('Database is not reachable — skipping migrations, seeders, permission seeding, the Passport client, and the admin user.');
                $this->line('  <fg=gray>Create/fix the database connection, then run: php artisan sk:install --resume</>');
                $this->newLine();
            }

            // Logo/favicon (and any local public-disk media) are served through
            // public/storage; a fresh app has no link yet.
            if (! file_exists(public_path('storage'))) {
                $this->step('Linking public storage', function () {
                    // Hosts that forbid symlinks make storage:link throw
                    // rather than fail: best effort, never fatal.
                    try {
                        return $this->runArtisan('storage:link');
                    } catch (\Throwable) {
                        return false;
                    }
                }, mandatory: false);
            }

            // 10. Passport keys + personal access client
            if ($this->confirmStep('Generate Passport encryption keys?')) {
                $this->step('Generating Passport keys', function () {
                    return $this->runArtisan('passport:keys', ['--force' => true]);
                });

                // The client is a row in oauth_clients: with no database it can
                // only fail, and as a mandatory step it would abort the install
                // on a raw SQLSTATE instead of the "not reachable" notice above.
                if ($databaseReachable) {
                    $this->step('Creating Passport personal access client', function () {
                        return $this->runArtisan('passport:client', ['--personal' => true, '--name' => config('app.name').' Personal Access Client', '--provider' => 'users', '--no-interaction' => true]);
                    });
                }

                // ROOT CAUSE FIX: passport:client is invoked with --no-interaction,
                // whose configurePrompts() flips the GLOBAL static
                // Laravel\Prompts\Prompt::$interactive to false. Laravel's
                // restorePrompts() only restores the output stream, NOT that flag, so
                // it leaks into every later step — the "Create admin user?" /
                // "Install npm?" confirms would silently auto-accept their default
                // (never asking the operator) and the required admin-detail prompts
                // would throw NonInteractiveValidationException. Re-assert this
                // command's own prompt interactivity before any further prompting.
                $this->configurePrompts($this->input);
            }

            // 11. Create admin user
            if ($databaseReachable && $this->confirmStep('Create default admin user?')) {
                $this->createAdminUser();
            }

            // 12. Install npm dependencies
            if ($this->confirmStep('Install npm dependencies and build assets?')) {
                $this->installFrontend($isFirstInstall);
            }

            // 12b. Finalize the encryption keys as the last setup action. Both
            // helpers are guarded — they generate only when the .env value is blank,
            // so an existing key (e.g. on re-install) is preserved and
            // already-encrypted data / sessions stay decryptable. The order matters:
            // key:generate rewrites .env, so the dedicated-key helper must read the
            // file AFTER it, never from a body captured before.
            //
            // The dedicated key normally already exists by now — it is generated
            // back at step 1c, before the seeders write anything encrypted. This
            // call is the safety net for the path where step 1c could not write
            // it (unsupported cipher at that moment, an APP_KEY guard abort); it
            // is a no-op whenever the key is already there.
            $this->step('Finalizing encryption keys', function () use ($isFirstInstall) {
                if (! $this->ensureAppKey(base_path('.env'))) {
                    return false;
                }

                $this->ensureDataEncryptionKey(base_path('.env'), $isFirstInstall);

                return true;
            });

            // 13. Save stub hashes for update tracking.
            //
            // Withheld on an incomplete install. The registry is the marker that
            // says "this application is installed" — writing it over a run that
            // never migrated would make the NEXT sk:install read a half-installed
            // app as a finished one and skip the guard that protects it.
            if (! $this->installIncomplete) {
                $this->saveStubHashes();
            }

            // Best-effort: the .codex mirror is a regenerable artifact — a
            // failure here must not mark an otherwise completed install failed.
            try {
                $this->mirrorAiSkills(skipped: (bool) $this->option('without-ai-skill'));
            } catch (\Throwable $e) {
                $this->components->warn('AI skills could not be mirrored to .codex/skills: '.$e->getMessage());
            }

        } catch (\Throwable $e) {
            // Progress is checkpointed after every completed step, so it is
            // already on disk here. Surface a concise, actionable message
            // instead of a raw stack trace and let the operator resume.
            $this->renderStepFailure($e);

            return self::FAILURE;
        }

        return $this->renderInstallSummary();
    }

    /**
     * Close the run: settle the checkpoint, print the summary, and return the
     * exit code the operator's shell (and CI) will see.
     *
     * Kept out of handle() because it is the whole fail-closed verdict in one
     * place — checkpoint retention, registry suppression and exit code have to
     * agree, and they are only assertable together.
     */
    private function renderInstallSummary(): int
    {
        // Install completed end-to-end — drop the checkpoint so the next run is
        // treated as a clean re-install, not a resume.
        //
        // An INCOMPLETE run keeps its checkpoint on purpose: the filesystem
        // steps that did finish stay recorded, so the `--resume` this command is
        // about to recommend genuinely resumes instead of republishing over
        // files the operator may have edited in the meantime.
        if (! $this->installIncomplete) {
            $this->clearProgress();
        }

        // Summary
        $this->newLine();
        if ($this->installIncomplete) {
            $this->components->error('Lvntr Starter Kit install is INCOMPLETE — the database steps did not run.');
        } else {
            $this->components->info('Lvntr Starter Kit installed successfully!');
        }
        $this->newLine();

        if (! empty($this->published)) {
            $this->components->twoColumnDetail('<fg=green>Published</>', count($this->published).' files');
        }
        if (! empty($this->skipped)) {
            $this->components->twoColumnDetail('<fg=yellow>Skipped</>', count($this->skipped).' files (already exist, use --force to overwrite)');
        }

        $this->printPreservedFiles();

        if ($this->ejectedDomains !== []) {
            $this->newLine();
            $this->components->twoColumnDetail(
                '<fg=green>Ejected domains</>',
                implode(', ', $this->ejectedDomains).' → app/Domain/ (consumer-owned)',
            );
            $this->line('  <fg=gray>The kit no longer ships runtime updates for these domains to you.</>');
            $this->line('  <fg=gray>To revert: delete the directories, remove the injected Event::listen lines</>');
            $this->line('  <fg=gray>from app/Providers/DomainServiceProvider.php, then run `composer dump-autoload`.</>');
            $this->line('  <fg=gray>To keep them in vendor next time: `php artisan sk:install --without-eject`.</>');
        }

        if ($this->installedRecipes !== []) {
            $this->newLine();
            $this->components->twoColumnDetail(
                '<fg=green>Optional modules</>',
                implode(', ', $this->installedRecipes),
            );
            $this->line('  <fg=gray>Review each package\'s own config/env before using it in production.</>');
        }

        // Non-fatal failures did not stop the install, so they are repeated here
        // — the closing screen is the only place the operator still reads.
        if ($this->bestEffortFailures !== []) {
            $this->newLine();
            $this->components->warn('These optional steps failed and were skipped:');
            foreach ($this->bestEffortFailures as $failed) {
                $this->line("  <fg=yellow>- {$failed}</>");
            }
        }

        $this->printConflictingFilesKept();

        $this->newLine();
        $this->components->warn('Run the following commands to ensure all components work correctly:');
        $this->line('  <fg=cyan>npm install && npm run build</>');
        $this->newLine();

        // Last thing on screen, and the exit code to match: whatever scrolled
        // past, the operator and their CI must both read this run as unfinished.
        if ($this->installIncomplete) {
            $this->renderIncompleteInstall();

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Delete the stock-Laravel files the kit stubs replace — on a FIRST install
     * only; on any other run record them for the closing report instead.
     *
     * The distinction is not cosmetic. package-lock.json pins the consumer's
     * entire dependency tree, vite.config.* carries whatever build config they
     * added, and resources/js/app.js may be their own entry point. Deleting
     * those on a re-install or an update destroyed work the installer has no
     * mandate over, and it happened silently.
     */
    private function removeConflictingDefaults(bool $isFirstInstall): void
    {
        $present = array_values(array_filter(
            $this->conflictingFiles,
            fn (string $file): bool => $this->files->exists(base_path($file)),
        ));

        if (! $isFirstInstall) {
            $this->conflictingFilesKept = $present;

            return;
        }

        foreach ($present as $file) {
            $this->files->delete(base_path($file));
        }
    }

    /**
     * Closing report for a run whose filesystem work finished but whose database
     * work never ran.
     *
     * The exit code is the load-bearing half of this: a consumer pipeline that
     * saw 0 here shipped an application with no schema, no permissions and no
     * admin user. The screen text exists so the operator reading the terminal
     * reaches the same conclusion the pipeline does.
     */
    private function renderIncompleteInstall(): void
    {
        $this->line('  <fg=yellow>Still missing:</>');
        $this->line('  <fg=gray>  migrations, seeders and permission seeding — the database was unreachable.</>');
        $this->line('  <fg=gray>  The update tracking registry was NOT written, and the resume checkpoint was</>');
        $this->line('  <fg=gray>  kept, so the steps that did finish will not be redone.</>');
        $this->newLine();
        $this->line('  <fg=yellow>Create/fix the database connection, then run:</>');
        $this->line('  <fg=cyan>php artisan sk:install --resume</>');
        $this->newLine();
        $this->line('  <fg=red;options=bold>Install INCOMPLETE — exiting non-zero.</>');
        $this->newLine();
    }

    /**
     * Report the stock-Laravel files a re-install found and deliberately did not
     * delete. Silence here would read as "there was nothing to do", which is the
     * opposite of the truth: the operator is the one who has to decide whether
     * their package-lock.json / vite.config still belongs next to the kit's.
     */
    private function printConflictingFilesKept(): void
    {
        if ($this->conflictingFilesKept === []) {
            return;
        }

        $this->newLine();
        $this->components->twoColumnDetail(
            '<fg=yellow>Kept</>',
            count($this->conflictingFilesKept).' default Laravel file(s) that conflict with the kit stubs',
        );

        foreach ($this->conflictingFilesKept as $path) {
            $this->line("  <fg=yellow>~</> {$path}");
        }

        $this->newLine();
        $this->line('  <fg=gray>Only a FIRST install deletes these — on a re-run they may be yours.</>');
        $this->line('  <fg=gray>Delete by hand if they are stock Laravel leftovers you no longer need.</>');
    }

    // ══════════════════════════════════════════════════════════════════════
    // STEP RUNNER
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Run a step with simple before/after output (no spinner).
     *
     * The callback's return value is the step's verdict: `false` means the step
     * failed. Anything else (including the `null` of a callback that only throws
     * on error) is success — that is what keeps every legacy step working.
     *
     * A failed MANDATORY step aborts the run: it throws, which the handle()
     * catch turns into `renderStepFailure()` + `self::FAILURE`. Because it never
     * reaches markStepComplete(), the checkpoint keeps the step pending and the
     * hash registry / clearProgress() at the end of handle() never run — a
     * failed install stays resumable instead of being recorded as done.
     *
     * A failed BEST-EFFORT step (frontend work) warns, is remembered for the
     * closing summary, and lets the install continue with its exit code intact.
     *
     * @return bool Whether the step succeeded.
     */
    private function step(string $label, callable $callback, bool $mandatory = true): bool
    {
        if ($this->stepAlreadyCompleted($label, (bool) $this->option('resume'), $this->completedSteps)) {
            $this->components->twoColumnDetail($label, '<fg=gray>SKIPPED (resume)</>');

            return true;
        }

        $this->currentStep = $label;
        $this->stepFailureDetail = null;
        $this->line("  <fg=gray>→</> {$label}...");

        $result = $callback();

        if ($result === false) {
            $detail = $this->stepFailureDetail ?? 'The step reported a failure.';
            $this->stepFailureDetail = null;

            if ($mandatory) {
                $this->components->twoColumnDetail($label, '<fg=red>FAILED</>');

                // Caught by handle()'s try/catch: renders the failed step + the
                // resume command and returns self::FAILURE.
                throw new \RuntimeException($detail);
            }

            $this->components->twoColumnDetail($label, '<fg=yellow>FAILED (non-fatal)</>');
            $this->line('  <fg=yellow>'.$detail.'</>');
            $this->bestEffortFailures[] = $label;
            $this->currentStep = null;

            return false;
        }

        $this->components->twoColumnDetail($label, '<fg=green>DONE</>');

        $this->markStepComplete($label);
        $this->currentStep = null;

        return true;
    }

    // ══════════════════════════════════════════════════════════════════════
    // REPORTS
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Report the files the publish loop refused to overwrite, as one group.
     *
     * The count alone is useless here — the operator needs the paths, because
     * the whole point of preserving a file is that they now have to decide
     * whether the version they kept is missing something the release shipped.
     * One line of instruction, not a paragraph: diff against the stub, or take
     * the packaged version knowingly — for everything (--force) or for the one
     * area they care about (sk:publish --tag).
     *
     * Two populations land here and read the same way to the operator: a file
     * they edited after the kit shipped it, and a file of their own at a path
     * the kit has only now started shipping to. In both cases the copy on disk
     * differs from the packaged version and the packaged version was not
     * written, which is why the wording talks about the difference rather than
     * about who made it.
     */
    private function printPreservedFiles(bool $dryRun = false): void
    {
        if ($this->preserved === []) {
            return;
        }

        $verb = $dryRun ? 'Would preserve' : 'Preserved';

        $this->newLine();
        $this->components->twoColumnDetail(
            "<fg=yellow>{$verb}</>",
            count($this->preserved).' files that differ from the packaged version (it was NOT written)',
        );

        foreach ($this->preserved as $path) {
            $this->line("  <fg=yellow>~</> {$path}");
        }

        $this->newLine();
        $this->line('  <fg=gray>Diff each against the same relative path under vendor/lvntr/laravel-starter-kit/stubs/</>');
        $this->line('  <fg=gray>and merge by hand, or take the packaged version and DISCARD what is on disk with</>');
        $this->line('  <fg=gray>`php artisan sk:install --force` (all of them) or</>');
        // {area} rather than <area>: the console formatter reads angle brackets
        // as style tags, and a placeholder is not worth the ambiguity.
        $this->line('  <fg=gray>`php artisan sk:publish --tag={area} --force` (one area only).</>');
    }

    /**
     * Report what a --dry-run install WOULD have published, having written
     * nothing.
     */
    private function renderDryRunPlan(): int
    {
        $this->newLine();
        $this->components->info('Dry run — nothing was written.');
        $this->newLine();

        $this->components->twoColumnDetail('<fg=green>Would publish</>', count($this->published).' files');
        $this->components->twoColumnDetail('<fg=yellow>Would skip</>', count($this->skipped).' files (preserved or intentionally deleted)');

        $this->printPreservedFiles(dryRun: true);

        // Only what --modules= named: a dry run must not open an interactive
        // prompt, so the selection is never asked for here.
        if (($recipes = $this->recipeKeysFromOption()) !== []) {
            $this->newLine();
            $this->components->twoColumnDetail(
                '<fg=green>Would install optional modules</>',
                implode(', ', $recipes),
            );
        }

        $this->newLine();
        $this->line('  <fg=gray>No .env change, no database configuration, no migration, no seeder,</>');
        $this->line('  <fg=gray>no npm install, and no hash-registry write were performed.</>');
        $this->line('  <fg=gray>Re-run without --dry-run to install.</>');
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Pure decision: should the stub publish force-overwrite existing files?
     * Only on an explicit --force OR a PRISTINE first install (no checkpoint).
     * A resumed/re-run install ($progressExisted) never force-overwrites, so a
     * half-finished first install cannot clobber files the operator edited
     * between attempts.
     */
    private function shouldForceOverwrite(bool $isFirstInstall, bool $progressExisted, bool $forceOption): bool
    {
        return $forceOption || ($isFirstInstall && ! $progressExisted);
    }

    /**
     * Render a concise, actionable failure message (no raw stack trace) telling
     * the operator which step failed and how to resume.
     */
    private function renderStepFailure(\Throwable $e): void
    {
        $step = $this->currentStep ?? 'setup';

        $this->newLine();
        $this->components->error("Step failed: {$step}");
        $this->line('  <fg=red>'.$e->getMessage().'</>');
        $this->newLine();
        $this->line('  <fg=yellow>Fix the issue above, then resume the install with:</>');
        $this->line('  <fg=cyan>php artisan sk:install --resume</>');
        $this->line('  <fg=gray>Completed steps are checkpointed and will be skipped on resume.</>');
        $this->newLine();

        // Single closing line: whatever scrolled past, the last thing on screen
        // names the failed step and the exact command that continues the run.
        $this->line("  <fg=red;options=bold>Install failed at step \"{$step}\" — resume with `php artisan sk:install --resume`.</>");
        $this->newLine();
    }

    // ══════════════════════════════════════════════════════════════════════
    // FRONTEND
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Install frontend dependencies and build.
     *
     * EVERY step here is best-effort by design: the kit must stay installable on
     * a machine with no Node toolchain (CI images, PHP-only deploy hosts). A
     * failure warns, prints the command to run by hand, and leaves the install's
     * exit code alone — promoting these to mandatory would start failing
     * installs that work today.
     *
     * `$isFirstInstall` decides the fate of `package-lock.json` — see the
     * lockfile branch below. It must agree with the flag `removeConflictingDefaults()`
     * was given, or the install reports a file as kept and then deletes it.
     */
    private function installFrontend(bool $isFirstInstall): void
    {
        // Guard the npm work behind a Node preflight so an old / missing Node
        // toolchain produces a clear skip + follow-up instructions instead of a
        // cryptic process failure mid-install.
        $node = $this->detectNodeMajorVersion();

        if ($node === null) {
            $this->components->warn('Node.js was not found on PATH — skipping npm install/build. Install Node 20.19+ (Vite 7 engine floor), then run: npm install && npm run build');

            return;
        }

        if ($node < 20) {
            $this->components->warn("Node.js v{$node} is too old (need 20.19+, Vite 7 engine floor) — skipping npm install/build. Upgrade Node, then run: npm install && npm run build");

            return;
        }

        $nodeModules = base_path('node_modules');
        $lockFile = base_path('package-lock.json');

        // 1. npm install
        //
        // BOTH pre-steps — clearing node_modules and deciding the lockfile —
        // live INSIDE the step, deliberately. On a `--resume` run this step is
        // already checkpointed and gets skipped, so anything sitting in front of
        // it would run against a tree the skipped step is supposed to own: the
        // lockfile the FIRST run's `npm install` had just written would be
        // deleted with nothing left to regenerate it, and the node_modules that
        // same run installed would be wiped while the install that fills it is
        // skipped — leaving the build step to fail on missing dependencies.
        if (! $this->step('Installing npm dependencies', function () use ($nodeModules, $lockFile, $isFirstInstall) {
            $this->clearNodeModules($nodeModules);
            $this->prepareLockFile($lockFile, $isFirstInstall);

            return $this->runProcessStep(['npm', 'install'], timeout: 300);
        }, mandatory: false)) {
            $this->renderFrontendGuidance('npm install && npm run build');

            return;
        }

        // 2. Clear config/route cache so wayfinder sees fresh routes
        $this->runProcess(['php', 'artisan', 'config:clear'], 'Clearing config cache');
        $this->runProcess(['php', 'artisan', 'route:clear'], 'Clearing route cache');

        // 3. Generate Wayfinder route TypeScript files (required for build; actions are unused)
        if (! $this->step('Generating Wayfinder types', function () {
            return $this->runProcessStep(['php', 'artisan', 'wayfinder:generate', '--skip-actions'], timeout: 60);
        }, mandatory: false)) {
            $this->components->warn('Wayfinder types could not be generated. Build will fail.');
            $this->renderFrontendGuidance('php artisan wayfinder:generate --skip-actions && npm run build');

            return;
        }

        // 4. Build frontend
        if (! $this->step('Building frontend assets', function () {
            return $this->runProcessStep(['npm', 'run', 'build'], timeout: 300);
        }, mandatory: false)) {
            $this->renderFrontendGuidance('npm run build');
        }
    }

    /**
     * Clear a stale `node_modules` right before `npm install` refills it.
     *
     * The tree is regenerated from the lockfile and holds no work of the
     * operator's, so removing it is always safe — but only when the install
     * that refills it actually runs. Called from inside the npm-install step so
     * a resumed run that skips that step leaves the tree the first run
     * installed alone.
     */
    private function clearNodeModules(string $nodeModules): void
    {
        if (! $this->files->isDirectory($nodeModules)) {
            return;
        }

        $this->line('  <fg=gray>Removing the old node_modules tree…</>');

        $this->files->deleteDirectory($nodeModules);
    }

    /**
     * Decide what happens to `package-lock.json` right before `npm install`.
     *
     * The lockfile is the app's pinned dependency graph, not a build artefact:
     * deleting it lets `npm install` resolve versions the app was never tested
     * against. On a FIRST install there is nothing of the operator's to lose,
     * and a stale lock left over from an unrelated package.json only gets in
     * the way. On a re-install it is kept — which is also what
     * removeConflictingDefaults() has already reported to the operator, so the
     * two must not disagree.
     *
     * Called from inside the npm-install step so a resumed run that skips that
     * step does not touch the lockfile either.
     */
    private function prepareLockFile(string $lockFile, bool $isFirstInstall): void
    {
        if (! $this->files->exists($lockFile)) {
            return;
        }

        if ($isFirstInstall) {
            $this->files->delete($lockFile);

            return;
        }

        $this->components->info('Keeping the existing package-lock.json — npm install will resolve against your pinned versions. Delete it by hand if you want a clean resolution.');
    }

    /**
     * The "run it by hand" guidance shipped with every non-fatal frontend
     * failure — the install continues, so the operator needs the exact command.
     */
    private function renderFrontendGuidance(string $command): void
    {
        $this->line('  <fg=yellow>Frontend assets were not built. Fix the issue above, then run:</>');
        $this->line("  <fg=cyan>{$command}</>");
        $this->newLine();
    }

    /**
     * Run a process silently, only for cache/clear type operations.
     *
     * Best-effort: a cache clear that fails is not worth stopping an install
     * over, but it is no longer swallowed — the next step (wayfinder) would
     * otherwise fail with a stale-route error and no hint of the cause.
     */
    private function runProcess(array $command, string $label): void
    {
        if (! $this->runProcessStep($command, timeout: 30)) {
            $this->components->warn($label.' failed: '.$this->stepFailureDetail);
            $this->stepFailureDetail = null;
        }
    }

    // ══════════════════════════════════════════════════════════════════════
    // SHARED HELPERS
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Whether this session may prompt the operator for input.
     *
     * Mirrors the exact condition Laravel uses to enable laravel/prompts
     * (Illuminate\Console\Concerns\ConfiguresPrompts): an interactive input AND
     * a real TTY on STDIN (or a unit-test run). A genuinely TTY-less session
     * (--no-interaction, real CI, piped stdin) must fall back to defaults rather
     * than fire a required prompt that would throw NonInteractiveValidationException.
     *
     * The `runningUnitTests()` arm reads like a test-only escape hatch and is
     * not one: it is copied from ConfiguresPrompts because this method has to
     * answer the same question that framework does — "will a prompt() call
     * actually run here?" — and under `php artisan test` the framework answers
     * yes. Dropping the arm would make canPrompt() disagree with the machinery
     * it is predicting, so a test could not exercise the interactive branch at
     * all. It does not weaken the destructive-migration gate either: prompts in
     * a test run resolve to their DEFAULT, and chooseMigrationStrategy()'s
     * default is 'migrate', never the fresh/destructive option — that one also
     * has to clear destructiveMigrationBlockReason() (APP_ENV, APP_DEBUG, the
     * row probe) and then a typed confirmation string. Behaviour unchanged.
     */
    private function canPrompt(): bool
    {
        if ($this->option('no-interaction')) {
            return false;
        }

        return ($this->input->isInteractive() && defined('STDIN') && stream_isatty(STDIN))
            || $this->getLaravel()->runningUnitTests();
    }

    /**
     * Confirm a step, auto-accepting in no-interaction mode.
     */
    private function confirmStep(string $question): bool
    {
        if ($this->option('no-interaction')) {
            return true;
        }

        return confirm($question, default: true);
    }

    /**
     * Render an absolute path relative to the app base for user-facing messages.
     */
    private function relativePath(string $path): string
    {
        $base = base_path().DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
