<?php

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\AsksDomainQuestions;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesDomainLayer;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesFrontend;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesHttpLayer;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesOptionalParts;
use Lvntr\StarterKit\Console\Commands\Concerns\RefusesPackageSourceTree;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Scaffold a new domain with all layers following the DDD-inspired architecture.
 *
 * Interactive wizard that prompts for:
 *   1. Domain (model) name
 *   2. Fields with types (one by one)
 *   3. Admin layer (Controller + Routes)
 *   4. API layer (Controller + Routes)
 *   5. Events & Listeners
 *   6. Optional extras (policy, factory, seeder, test, permissions, relations, export)
 *
 * All prompts can be bypassed with arguments/options for CI or scripting:
 *   php artisan make:sk-domain Student --fields="name:string,email:string" --admin --api --events
 *   php artisan make:sk-domain Student --fields="name:string" --no-api --no-events
 *
 * --dry-run lists the files a run would create, update or skip (-v prints their contents).
 */
class MakeDomainCommand extends Command
{
    use AsksDomainQuestions;
    use GeneratesDomainLayer;
    use GeneratesFrontend;
    use GeneratesHttpLayer;
    use GeneratesOptionalParts;
    use RefusesPackageSourceTree;

    protected $signature = 'make:sk-domain
        {name? : The domain name (e.g. Student, Product, Category)}
        {--fields= : Comma-separated fields with types (e.g. name:string,age:integer)}
        {--id-type= : ID type: id, uuid, or ulid (default: id)}
        {--api : Generate API controller and routes}
        {--no-api : Skip API controller and routes}
        {--admin : Generate Admin controller and routes}
        {--no-admin : Skip Admin controller and routes}
        {--events : Generate events and listeners}
        {--no-events : Skip events and listeners}
        {--soft-deletes : Enable soft deletes on the model and migration}
        {--no-soft-deletes : Disable soft deletes on the model and migration}
        {--vue= : Vue page generation: none, empty, or full}
        {--vue-fields : Include model fields in DataTable columns and FormBuilder}
        {--no-vue-fields : Skip model fields in Vue components (only id)}
        {--from-migration= : Parse fields from existing migration file (e.g. 2026_03_21_create_products_table.php)}
        {--from-table= : Read fields from an existing database table}
        {--with-policy : Generate a Policy class (opt-in)}
        {--with-factory : Generate a ModelFactory class (opt-in)}
        {--with-seeder : Generate a Seeder class (opt-in)}
        {--with-test : Generate a Pest feature test file (opt-in)}
        {--with-permissions : Register the resource in config/permission-resources.php (opt-in)}
        {--with-export : Add a CSV export to the datatable; needs --admin and --vue=full, implies --with-permissions (opt-in)}
        {--with-relations : Interactively define Eloquent relations (opt-in)}
        {--relations= : Comma-separated relations, e.g. "belongsTo:User,hasMany:Comment,morphTo:commentable"}
        {--with= : Comma-separated shorthand for multiple opt-in flags (e.g. policy,factory,test,seeder,permissions,relations,export)}
        {--dry-run : List the files that would be created, updated or skipped, without writing anything (-v prints contents)}';

    protected $description = 'Scaffold a complete domain interactively (Model, DTO, Actions, Events, Controllers, Routes)';

    protected $aliases = ['make:domain', 'sk-make:domain'];

    /** Domain name variants */
    private string $dn;         // StudlyCase  e.g. Student

    private string $dnPlural;   // StudlyCase  e.g. Students

    private string $dnSnake;    // snake_case  e.g. student or school_student

    private string $dnPSnake;   // snake_case  e.g. students

    /** @var list<string> */
    private array $domainSegments = [];

    private string $domainPath; // slash path e.g. Student or School/Student

    private string $domainNamespace; // namespace path e.g. Student or School\Student

    /** @var array<int, array{name: string, type: string, nullable?: bool, hasDefault?: bool, wide?: bool}> the flags come from an existing column */
    private array $fields = [];

    /** ID type: 'id' (auto-increment), 'uuid', or 'ulid' */
    private string $idType = 'id';

    /** Layer flags resolved from options or interactive prompts */
    private bool $withApi = false;

    private bool $withAdmin = false;

    private bool $withEvents = false;

    private bool $withSoftDeletes = false;

    /** Vue page generation: 'none', 'empty', or 'full' */
    private string $vueMode = 'none';

    /** Whether to include model fields in Vue components */
    private bool $withVueFields = false;

    /** Whether domain is being created from an existing migration (or existing table) */
    private bool $fromMigration = false;

    /** Existing table the model binds to (--from-table); null = derived from the domain name */
    private ?string $tableName = null;

    // ── Opt-in flags (v2) ────────────────────────────────────────────────

    private bool $withPolicy = false;

    private bool $withFactory = false;

    private bool $withSeeder = false;

    private bool $withTest = false;

    private bool $withPermissions = false;

    private bool $withRelations = false;

    private bool $withExport = false;

    /** Whether the operator typed the fields in the wizard (not --fields, a migration, a table or -n) */
    private bool $askedFields = false;

    private bool $dryRun = false;

    /** @var list<string> Columns of an existing table or migration that look secret: hidden and not generated */
    private array $secretColumns = [];

    /**
     * What a --dry-run would leave on disk: path → content, or null for content
     * another generator writes. Empty in a real run.
     *
     * @var array<string, string|null>
     */
    private array $plannedFiles = [];

    /**
     * Parsed relation definitions.
     *
     * Each item: ['type' => 'belongsTo'|'hasMany'|'morphTo', 'related' => 'ModelName', 'name' => 'method_name']
     *
     * @var list<array{type: string, related: string, name: string}>
     */
    private array $relations = [];

    /**
     * Foreign key column of each belongsTo relation → name of the related model.
     *
     * @var array<string, string>
     */
    private array $foreignKeys = [];

    /** @var array<string, string> Blueprint key method of the columns read from an existing table or migration */
    private array $importedKeyMethods = [];

    /** Available field types for the interactive prompt */
    private const FIELD_TYPES = [
        'string',
        'integer',
        'bigInteger',
        'unsignedBigInteger',
        'float',
        'decimal',
        'boolean',
        'text',
        'longText',
        'json',
        'date',
        'dateTime',
        'timestamp',
        'translatable',
        'media',
    ];

    /**
     * Upload limits of a `media` field, written into the generated requests and the form.
     */
    private const MEDIA_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    private const MEDIA_MAX_KILOBYTES = 10240;

    private const MEDIA_MAX_FILES = 20;

    /** Short names accepted in --fields, although the wizard does not offer them */
    private const FIELD_TYPE_ALIASES = ['int' => 'integer', 'bool' => 'boolean', 'double' => 'float'];

    /** Columns that can name a related record in the form's select, best first */
    private const LABEL_COLUMNS = ['name', 'title', 'label', 'email', 'code'];

    /**
     * Database column type → field type (--from-table). Keys are lowercase driver type names
     * (MySQL/MariaDB `data_type`, SQLite declared type, PostgreSQL `typname`); the full column
     * `type` is looked up before `type_name`, so `tinyint(1)` wins over `tinyint`. Unknown → string.
     */
    private const DB_TYPE_TO_FIELD_TYPE = [
        'tinyint(1)' => 'boolean',
        'boolean' => 'boolean',
        'bool' => 'boolean',
        'varchar' => 'string',
        'char' => 'string',
        'bpchar' => 'string',
        'tinytext' => 'string',
        'enum' => 'string',
        'uuid' => 'string',
        'text' => 'text',
        'mediumtext' => 'text',
        'longtext' => 'longText',
        'int' => 'integer',
        'integer' => 'integer',
        'int2' => 'integer',
        'int4' => 'integer',
        'smallint' => 'integer',
        'tinyint' => 'integer',
        'mediumint' => 'integer',
        'year' => 'integer',
        'bigint' => 'bigInteger',
        'int8' => 'bigInteger',
        'decimal' => 'decimal',
        'numeric' => 'decimal',
        'float' => 'float',
        'float4' => 'float',
        'float8' => 'float',
        'double' => 'float',
        'double precision' => 'float',
        'real' => 'float',
        'json' => 'json',
        'jsonb' => 'json',
        'date' => 'date',
        'datetime' => 'dateTime',
        'timestamp' => 'timestamp',
        'timestamptz' => 'timestamp',
    ];

    public function handle(): int
    {
        // Artisan::call() runs the same object again, e.g. a preview and then the real run.
        $this->fields = $this->relations = $this->foreignKeys = $this->importedKeyMethods = $this->plannedFiles = $this->secretColumns = [];
        $this->tableName = null;
        $this->idType = 'id';
        $this->vueMode = 'none';
        $this->fromMigration = $this->askedFields = $this->withVueFields = $this->withSoftDeletes = false;
        $this->withPolicy = $this->withFactory = $this->withSeeder = $this->withTest = false;
        $this->withPermissions = $this->withRelations = $this->withExport = false;
        $this->dryRun = (bool) $this->option('dry-run');

        if (! $this->dryRun && $this->isPackageSourceTree()) {
            return $this->renderPackageSourceTreeStop();
        }

        $this->keepPipedAnswersWorking();

        $tableOption = $this->option('from-table');

        if ($tableOption && ($this->option('from-migration') || $this->option('fields'))) {
            $this->error('--from-table cannot be combined with --from-migration or --fields.');

            return self::FAILURE;
        }

        if (! $this->askDomainName()) {
            return self::FAILURE;
        }

        // --from-migration: parse fields, id-type, soft-deletes from existing migration
        $migrationOption = $this->option('from-migration');

        if ($tableOption) {
            // The table already exists — reuse the --from-migration path (no migration, no id/soft-delete prompts)
            if (! $this->parseFieldsFromTable($tableOption) || ! $this->fieldNamesAreFree()) {
                return self::FAILURE;
            }

            $this->fromMigration = true;
        } elseif ($migrationOption) {
            if (! $this->parseFieldsFromMigration($migrationOption) || ! $this->fieldNamesAreFree()) {
                return self::FAILURE;
            }

            $this->fromMigration = true;
        } else {
            $this->askFields();

            if (! $this->fieldNamesAreFree()) {
                return self::FAILURE;
            }

            $this->askIdType();

            if (! $this->mediaFitsIdType()) {
                return self::FAILURE;
            }
        }

        if (! $this->existingModelHidesSecrets()) {
            return self::FAILURE;
        }

        $this->askLayers();
        $this->resolveOptInFlags();

        if ($this->withExport && ! ($this->withAdmin && $this->vueMode === 'full')) {
            $this->error('--with-export needs the Admin layer and full Vue pages (--admin --vue=full). Nothing was written.');

            return self::FAILURE;
        }

        if ($this->withRelations) {
            $this->askRelations();
            $this->addForeignKeyFields();
        }

        if ($this->fieldsOfType('media') !== [] && in_array('media', array_column($this->relations, 'name'), true)) {
            $this->error("A relation cannot be named 'media' next to a media field: it would replace the relation that holds the files. Nothing was written.");

            return self::FAILURE;
        }

        if (! $this->showSummaryAndConfirm()) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->info($this->dryRun
            ? "🔎 Dry run — files for domain: {$this->domainPath}"
            : "🏗  Creating domain: {$this->domainPath}");
        $this->newLine();

        $this->createModel();

        if (! $this->fromMigration) {
            $this->populateMigration();
        }
        $this->createDTO();
        $this->createActions();

        if ($this->withEvents) {
            $this->createEvents();
            $this->createListeners();
        }

        if ($this->withAdmin) {
            $this->createFormRequests('Admin');
            $this->createAdminController();
        }

        if ($this->withApi) {
            $this->createFormRequests('Api');
            $this->createApiController();
        }

        $this->registerInServiceProvider();

        if ($this->withAdmin) {
            $this->appendAdminRoutes();
        }

        if ($this->withApi) {
            $this->appendApiRoutes();
        }

        if ($this->vueMode !== 'none' && $this->withAdmin) {
            $this->createTypeDefinition();
            $this->createVuePages();

            if ($this->vueMode === 'full') {
                $this->createDatatableQuery();
                $this->createAdminResource();
            }
        }

        // ── Opt-in extras (v2) ───────────────────────────────────────────
        if ($this->withPolicy) {
            $this->createPolicy();
        }

        if ($this->withFactory) {
            $this->createFactory();
        }

        if ($this->withSeeder) {
            $this->createSeeder();
        }

        if ($this->withTest) {
            $this->createTest();
        }

        if ($this->withPermissions) {
            $this->registerPermissions();
        }

        if ($this->relations !== []) {
            $this->applyRelations();
        }

        if ($this->dryRun) {
            $this->showPlannedFiles();

            return self::SUCCESS;
        }

        $this->newLine();
        $this->info("✅ Domain '{$this->domainPath}' created successfully!");
        $this->newLine();
        $this->table(['Layer', 'Files'], $this->getFileSummaryTable());
        $this->newLine();
        $this->warn('📌 TODO:');
        $step = 1;

        if (! $this->fromMigration) {
            $this->line("   {$step}. Check migration content: database/migrations/");
            $step++;
        }

        $this->line("   {$step}. Check FormRequest validation rules");
        $step++;
        $this->line("   {$step}. Run: php artisan migrate");
        $step++;

        if ($this->withAdmin && $this->vueMode === 'none') {
            $this->line("   {$step}. Create Inertia pages: resources/js/pages/{$this->inertiaPagePath('')}");
            $step++;
        }

        if ($this->withPermissions) {
            $this->line("   {$step}. Translate the 'tr' label and assign '{$this->dnPSnake}' abilities to roles in config/permission-resources.php, then run: php artisan sk:seed-permissions");
        }

        return self::SUCCESS;
    }

    // ══════════════════════════════════════════════════════════════════════
    // ADMIN RESOURCE
    // ══════════════════════════════════════════════════════════════════════

    private function createAdminResource(): void
    {
        $namespace = $this->adminResourceNamespace();
        $dir = $this->adminResourceDirectory();
        $modelClass = $this->modelClass();

        $resourceFields = collect($this->fields)
            ->reject(fn (array $field): bool => $field['name'] === 'password')
            ->map(fn ($f) => match ($f['type']) {
                // The form edits the locale map, the table shows one string.
                'translatable' => "            '{$f['name']}' => \$this->getTranslations('{$f['name']}'),\n"
                    ."            '{$f['name']}_current' => TranslatableQueryHelpers::resourceShape(\$this->resource, '{$f['name']}')['current'],",
                // Without the relation (the table) neither key is sent and no query runs.
                'media' => "            '{$f['name']}' => \$this->whenLoaded('media', fn () => \$this->getMedia('{$f['name']}')->pluck('id')->all()),\n"
                    ."            '{$f['name']}_media' => \$this->whenLoaded('media', fn () => \$this->getMediaForForm('{$f['name']}')),",
                default => "            '{$f['name']}' => \$this->{$f['name']},",
            })
            ->implode("\n");
        $helperImport = $this->fieldsOfType('translatable') === []
            ? ''
            : "\nuse Lvntr\\StarterKit\\Support\\TranslatableQueryHelpers;";

        $this->putFile("{$dir}/{$this->dn}Resource.php", <<<PHP
<?php

namespace {$namespace};

use {$modelClass};
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;{$helperImport}

/**
 * @mixin {$this->dn}
 */
class {$this->dn}Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request \$request): array
    {
        return [
            'id' => \$this->id,
{$resourceFields}
            'created_at' => to_api_date(\$this->created_at),
            'updated_at' => to_api_date(\$this->updated_at),
        ];
    }
}
PHP);

        $this->step('  ✓ Admin Resource: <info>'.str_replace(base_path().'/', '', "{$dir}/{$this->dn}Resource.php").'</info>');
    }

    // ══════════════════════════════════════════════════════════════════════
    // HELPERS
    // ══════════════════════════════════════════════════════════════════════

    /** Database table the model binds to — the --from-table value, else derived from the domain name. */
    private function modelTable(): string
    {
        return $this->tableName ?? $this->dnPSnake;
    }

    private function modelPath(): string
    {
        return app_path("Models/{$this->domainPath}.php");
    }

    private function modelClass(): string
    {
        return "App\\Models\\{$this->domainNamespace}";
    }

    private function modelNamespace(): string
    {
        $segments = $this->modelNamespaceSegments();

        return implode('\\', $segments);
    }

    /**
     * @return list<string>
     */
    private function modelNamespaceSegments(): array
    {
        return array_merge(['App', 'Models'], array_slice($this->domainSegments, 0, -1));
    }

    private function domainBasePath(): string
    {
        return app_path("Domain/{$this->domainPath}");
    }

    private function domainClassNamespace(string $suffix = ''): string
    {
        return 'App\\Domain\\'.$this->domainNamespace.($suffix !== '' ? "\\{$suffix}" : '');
    }

    private function requestDirectory(string $layer): string
    {
        return app_path("Http/Requests/{$layer}/{$this->domainPath}");
    }

    private function requestNamespace(string $layer): string
    {
        return 'App\\Http\\Requests\\'.$layer.'\\'.$this->domainNamespace;
    }

    private function controllerDirectory(string $layer): string
    {
        $nestedPath = $this->domainDirectoryPath();

        return app_path(
            trim("Http/Controllers/{$layer}/{$nestedPath}", '/')
        );
    }

    private function controllerPath(string $layer): string
    {
        return $this->controllerDirectory($layer)."/{$this->dn}Controller.php";
    }

    private function controllerNamespace(string $layer): string
    {
        $namespace = "App\\Http\\Controllers\\{$layer}";
        $nestedNamespace = $this->domainDirectoryNamespace();

        return $nestedNamespace === '' ? $namespace : "{$namespace}\\{$nestedNamespace}";
    }

    private function providerAlias(string $suffix): string
    {
        return implode('', $this->domainSegments).$suffix;
    }

    private function adminResourceNamespace(): string
    {
        return 'App\\Http\\Resources\\Admin\\'.$this->domainNamespace;
    }

    private function adminResourceDirectory(): string
    {
        return app_path("Http/Resources/Admin/{$this->domainPath}");
    }

    private function domainDirectoryPath(): string
    {
        return implode('/', array_slice($this->domainSegments, 0, -1));
    }

    private function domainDirectoryNamespace(): string
    {
        return implode('\\', array_slice($this->domainSegments, 0, -1));
    }

    // ── File access ──────────────────────────────────────────────────────
    // Every generated file is written, read and looked up through the methods
    // below. With --dry-run they work on $plannedFiles instead of the disk, so
    // the preview runs the same steps as a real run.

    /** Create $path; an existing file is left alone. */
    private function putFile(string $path, string $content): void
    {
        if ($this->fileExists($path)) {
            $this->skipFile($path, 'Already exists: '.str_replace(base_path().'/', '', $path));

            return;
        }

        $this->writeFile($path, $content);
    }

    /** Create or overwrite $path. */
    private function writeFile(string $path, string $content): void
    {
        if ($this->dryRun) {
            $this->plannedFiles[$path] = $content;

            return;
        }

        $this->ensureDirectory(dirname($path));

        file_put_contents($path, $content);
    }

    /** Leave an existing file as it is; a dry run lists it as skipped. */
    private function skipFile(string $path, ?string $notice = null): void
    {
        if ($this->dryRun) {
            if (! array_key_exists($path, $this->plannedFiles)) {
                $this->plannedFiles[$path] = (string) file_get_contents($path);
            }

            return;
        }

        if ($notice !== null) {
            $this->warn("  ⏭  {$notice}");
        }
    }

    private function fileExists(string $path): bool
    {
        return array_key_exists($path, $this->plannedFiles) || file_exists($path);
    }

    private function readFile(string $path): string
    {
        return $this->plannedFiles[$path] ?? (string) file_get_contents($path);
    }

    /** The newest create-table migration of this domain, planned or on disk. */
    private function findMigration(): ?string
    {
        $directory = database_path('migrations');
        $suffix = "_create_{$this->dnPSnake}_table.php";

        $files = array_merge(
            glob("{$directory}/*{$suffix}") ?: [],
            array_filter(
                array_keys($this->plannedFiles),
                fn (string $path): bool => dirname($path) === $directory && str_ends_with($path, $suffix),
            ),
        );

        sort($files);

        return array_pop($files);
    }

    /**
     * Let Laravel's generators create the default factory and the empty migration.
     * A dry run plans both without calling them.
     */
    private function runModelGenerators(): void
    {
        if ($this->dryRun) {
            $factory = database_path("factories/{$this->domainPath}Factory.php");

            if ($this->fileExists($factory)) {
                $this->skipFile($factory);
            } else {
                $this->plannedFiles[$factory] = null;
            }

            if (! $this->fromMigration) {
                $this->plannedFiles[database_path('migrations').'/'.date('Y_m_d_His')."_create_{$this->dnPSnake}_table.php"] = null;
            }

            return;
        }

        // Without app/Models, make:model would write the model to app/ instead.
        $this->ensureDirectory(dirname($this->modelPath()));

        $this->callSilently('make:model', ['name' => $this->domainPath, '-f' => true]);

        if (! $this->fromMigration) {
            $this->callSilently('make:migration', ['name' => "create_{$this->dnPSnake}_table", '--create' => $this->dnPSnake]);
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
    }

    /** Progress line of a finished step; silent in a dry run, which lists the files instead. */
    private function step(string $message): void
    {
        if (! $this->dryRun) {
            $this->line($message);
        }
    }

    /** Print what a real run would do with each file, by comparing the plan with the disk. */
    private function showPlannedFiles(): void
    {
        $counts = ['create' => 0, 'update' => 0, 'skip' => 0];

        foreach ($this->plannedFiles as $path => $content) {
            $action = match (true) {
                ! file_exists($path) => 'create',
                $content === file_get_contents($path) => 'skip',
                default => 'update',
            };
            $color = ['create' => 'green', 'update' => 'yellow', 'skip' => 'gray'][$action];
            $relativePath = preg_replace('#/+#', '/', str_replace([base_path(), '\\'], ['', '/'], $path));

            $counts[$action]++;
            $this->line(sprintf('  <fg=%s>%-6s</> %s', $color, $action, ltrim((string) $relativePath, '/')));

            if ($action !== 'skip' && $this->output->isVerbose()) {
                // Raw: generated Vue and PHP hold tags the console formatter would swallow.
                $this->output->writeln($content ?? '(default content of make:factory)', OutputInterface::OUTPUT_RAW);
                $this->newLine();
            }
        }

        $this->newLine();
        $this->info("Dry run: {$counts['create']} to create, {$counts['update']} to update, {$counts['skip']} skipped. Nothing was written.");
    }

    /**
     * Add $import above the file's first top-level import, or below the
     * namespace when it has none.
     */
    private function ensureUseImport(string $content, string $import): string
    {
        if (str_contains($content, $import)) {
            return $content;
        }

        if (preg_match('/^use [^;(]+;/m', $content, $match, PREG_OFFSET_CAPTURE) === 1) {
            return substr_replace($content, $import."\n", $match[0][1], 0);
        }

        return preg_replace_callback(
            '/^namespace [^;]+;\n/m',
            static fn (array $match): string => $match[0]."\n".$import."\n",
            $content,
            1
        ) ?? $content;
    }

    /**
     * @param  list<string>  $lines
     */
    private function ensureBootLines(string $content, array $lines): string
    {
        $missingLines = array_values(array_filter($lines, fn (string $line): bool => ! str_contains($content, $line)));

        if ($missingLines === []) {
            return $content;
        }

        return preg_replace_callback(
            '/public function boot\(\): void\s*\{\n(?P<body>[\s\S]*?)^\s*\}/m',
            function (array $matches) use ($missingLines): string {
                $body = rtrim($matches['body'], "\n");
                $body .= ($body === '' ? '' : "\n").implode("\n", $missingLines)."\n";

                return "public function boot(): void\n    {\n{$body}    }";
            },
            $content,
            1
        ) ?? $content;
    }

    private function phpType(string $type): string
    {
        return match ($type) {
            'integer', 'int', 'bigInteger', 'unsignedBigInteger' => 'int',
            'float', 'double', 'decimal' => 'float',
            'boolean', 'bool' => 'bool',
            'translatable' => 'array',
            'media' => '?array',
            default => 'string',
        };
    }

    /**
     * Whether an existing column may be empty. A password has its own rules, and
     * the DTO always gets the current one.
     *
     * @param  array{name: string, type: string, nullable?: bool, hasDefault?: bool, wide?: bool}  $field
     */
    private function isNullable(array $field): bool
    {
        return ($field['nullable'] ?? false) && $field['name'] !== 'password';
    }

    private function isValidDomainName(string $raw): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_-]*(?:[\/\\\\][A-Za-z][A-Za-z0-9_-]*)*$/', $raw) === 1;
    }

    /** Whether a field of this name holds a plain value, i.e. is not translatable or media. */
    private function hasField(string $name): bool
    {
        return in_array($name, array_column($this->plainFields(), 'name'), true);
    }

    /**
     * Names of the fields of one type.
     *
     * @return list<string>
     */
    private function fieldsOfType(string $type): array
    {
        return array_column(array_filter($this->fields, fn (array $field): bool => $field['type'] === $type), 'name');
    }

    /**
     * The fields that are neither translatable nor media.
     *
     * @return array<int, array{name: string, type: string, nullable?: bool, hasDefault?: bool, wide?: bool}>
     */
    private function plainFields(): array
    {
        return array_filter($this->fields, fn (array $field): bool => ! in_array($field['type'], ['translatable', 'media'], true));
    }

    /**
     * The fields with a database column: all but media.
     *
     * @return array<int, array{name: string, type: string, nullable?: bool, hasDefault?: bool, wide?: bool}>
     */
    private function columnFields(): array
    {
        return array_filter($this->fields, fn (array $field): bool => $field['type'] !== 'media');
    }

    /** Whether an imported column looks secret. `password` is a supported field with its own handling. */
    private function isSecretColumn(string $name): bool
    {
        return $name !== 'password'
            && preg_match('/(^|_)(password|password_hash|passwd|secret|token|api_key|private_key|recovery_codes)$/i', $name) === 1;
    }

    private function warnAboutSecretColumns(): void
    {
        if ($this->secretColumns !== []) {
            $this->warn('  ⚠  These columns look secret, so the model hides them and the module does not use them: '
                .implode(', ', $this->secretColumns).'. If one is required, set it in the generated Create action.');
        }
    }

    /** An existing model is kept as it is, and the generated controllers return it whole. */
    private function existingModelHidesSecrets(): bool
    {
        if ($this->secretColumns === [] || ! $this->fileExists($this->modelPath())) {
            return true;
        }

        $class = $this->modelClass();
        $shown = array_unique($this->secretColumns);

        if (class_exists($class)) {
            $model = new $class;
            $shown = array_diff($shown, $model->getHidden());
            $shown = $model->getVisible() === [] ? $shown : array_intersect($shown, $model->getVisible());
        }

        if ($shown !== []) {
            $this->error("{$class} already exists and does not hide: ".implode(', ', $shown).'. Add them to its $hidden and run the command again. Nothing was written.');
        }

        return $shown === [];
    }

    /** Refuse names that would collide with what a password, translatable or media field generates. */
    private function fieldNamesAreFree(): bool
    {
        $names = array_column($this->fields, 'name');

        if ($this->fieldsOfType('media') !== [] && in_array('media', $names, true)) {
            $this->error("A field cannot be named 'media' in a domain with a media field: it would shadow the relation that holds the files. Nothing was written.");

            return false;
        }

        if ($this->hasField('password') && in_array('password_confirmation', $names, true)) {
            $this->error("A 'password' field brings its own confirmation input; 'password_confirmation' would be stored as plain text. Remove it from the fields or the table. Nothing was written.");

            return false;
        }

        foreach (['translatable' => '_current', 'media' => '_media'] as $type => $suffix) {
            foreach ($this->fieldsOfType($type) as $name) {
                if (in_array($name.$suffix, $names, true)) {
                    $this->error("Field '{$name}{$suffix}' collides with the key generated for '{$name}:{$type}'. Rename one of them. Nothing was written.");

                    return false;
                }
            }
        }

        return true;
    }

    /**
     * `media.model_id` is a native uuid column on PostgreSQL and on MariaDB 10.7+: it
     * cannot hold the integer or ULID key of the record a file belongs to.
     */
    private function mediaFitsIdType(): bool
    {
        if ($this->idType === 'uuid'
            || $this->fieldsOfType('media') === []
            || ! in_array(DB::connection()->getDriverName(), ['mariadb', 'pgsql'], true)) {
            return true;
        }

        try {
            if (! Schema::hasTable('media')) {
                $this->error('The media table does not exist yet, so its key type cannot be checked. Run the migrations first, or use --id-type=uuid. Nothing was written.');

                return false;
            }

            $column = Schema::getColumnType('media', 'model_id');
        } catch (Throwable) {
            $this->warn('⚠  The media table could not be read. If its model_id column is a uuid, a media field needs --id-type=uuid.');

            return true;
        }

        if ($column !== 'uuid') {
            return true;
        }

        $this->error("A media field needs --id-type=uuid on this database: the media table stores the owner in a uuid column, which cannot hold '{$this->idType}' keys. Nothing was written.");

        return false;
    }

    /** @return array<int, array{string, string}> */
    private function getFileSummaryTable(): array
    {
        $rows = [
            ['Model', "app/Models/{$this->domainPath}.php"],
            ['Migration', "database/migrations/xxx_create_{$this->dnPSnake}_table.php"],
            ['Factory', "database/factories/{$this->domainPath}Factory.php"],
            ['DTO', "app/Domain/{$this->domainPath}/DTOs/{$this->dn}DTO.php"],
            ['Actions', "app/Domain/{$this->domainPath}/Actions/ (Create, Update, Delete)"],
        ];

        if ($this->withEvents) {
            $rows[] = ['Events', "app/Domain/{$this->domainPath}/Events/ (Created, Updated, Deleted)"];
            $rows[] = ['Listeners', "app/Domain/{$this->domainPath}/Listeners/ (Log*)"];
            $rows[] = ['Provider', 'app/Providers/DomainServiceProvider.php (updated)'];
        }

        if ($this->withAdmin) {
            $rows[] = ['Admin Controller', str_replace(base_path().'/', '', $this->controllerPath('Admin'))];
            $rows[] = ['Admin Requests', "app/Http/Requests/Admin/{$this->domainPath}/ (Store, Update)"];
            $rows[] = ['Admin Routes', "routes/web/{$this->dnPSnake}-route.php"];
        }

        if ($this->withApi) {
            $rows[] = ['API Controller', str_replace(base_path().'/', '', $this->controllerPath('Api'))];
            $rows[] = ['API Requests', "app/Http/Requests/Api/{$this->domainPath}/ (Store, Update)"];
            $rows[] = ['API Routes', "routes/api/{$this->dnPSnake}-route.php"];
        }

        if ($this->vueMode === 'empty') {
            $rows[] = ['Type Definition', "resources/js/types/{$this->dnSnake}.ts"];
            $rows[] = ['Vue Pages', "resources/js/pages/{$this->inertiaPagePath('Index.vue')}"];
        } elseif ($this->vueMode === 'full') {
            $rows[] = ['Type Definition', "resources/js/types/{$this->dnSnake}.ts"];
            $rows[] = ['Vue Pages', "resources/js/pages/{$this->inertiaPagePath('')} (Index, Create, Edit, Form)"];
            $rows[] = ['DatatableQuery', "app/Domain/{$this->domainPath}/Queries/{$this->dn}DatatableQuery.php"];
            $rows[] = ['Admin Resource', "app/Http/Resources/Admin/{$this->domainPath}/{$this->dn}Resource.php"];
        }

        // Opt-in extras (v2)
        if ($this->withPolicy) {
            $rows[] = ['Policy', "app/Policies/{$this->dn}Policy.php"];
        }

        if ($this->withFactory) {
            $rows[] = ['Factory', "database/factories/{$this->domainPath}Factory.php (explicit)"];
        }

        if ($this->withSeeder) {
            $rows[] = ['Seeder', "database/seeders/{$this->dn}Seeder.php"];
        }

        if ($this->withTest) {
            $rows[] = ['Test', "tests/Feature/{$this->domainPath}Test.php"];
        }

        if ($this->withPermissions) {
            $rows[] = ['Permissions', 'config/permission-resources.php (updated)'];
        }

        if ($this->relations !== []) {
            $rows[] = ['Relations', collect($this->relations)->map(fn ($r) => "{$r['type']}:{$r['related']}")->implode(', ')];
        }

        return $rows;
    }
}
