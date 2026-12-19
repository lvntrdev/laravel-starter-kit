<?php

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\AsksDomainQuestions;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesDomainLayer;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesFrontend;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesHttpLayer;
use Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain\GeneratesOptionalParts;
use Lvntr\StarterKit\Console\Commands\Concerns\RefusesPackageSourceTree;

/**
 * Scaffold a new domain with all layers following the DDD-inspired architecture.
 *
 * Interactive wizard that prompts for:
 *   1. Domain (model) name
 *   2. Fields with types (one by one)
 *   3. Admin layer (Controller + Routes)
 *   4. API layer (Controller + Routes)
 *   5. Events & Listeners
 *
 * All prompts can be bypassed with arguments/options for CI or scripting:
 *   php artisan make:sk-domain Student --fields="name:string,email:string" --admin --api --events
 *   php artisan make:sk-domain Student --fields="name:string" --no-api --no-events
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
        {--with-relations : Interactively define Eloquent relations (opt-in)}
        {--relations= : Comma-separated relations, e.g. "belongsTo:User,hasMany:Comment,morphTo:commentable"}
        {--with= : Comma-separated shorthand for multiple opt-in flags (e.g. policy,factory,test,seeder,relations)}';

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

    /** @var array<int, array{name: string, type: string}> */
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

    /**
     * Parsed relation definitions.
     *
     * Each item: ['type' => 'belongsTo'|'hasMany'|'morphTo', 'related' => 'ModelName', 'name' => 'method_name']
     *
     * @var list<array{type: string, related: string, name: string}>
     */
    private array $relations = [];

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
    ];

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
        if ($this->isPackageSourceTree()) {
            return $this->renderPackageSourceTreeStop();
        }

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
            if (! $this->parseFieldsFromTable($tableOption)) {
                return self::FAILURE;
            }

            $this->fromMigration = true;
        } elseif ($migrationOption) {
            if (! $this->parseFieldsFromMigration($migrationOption)) {
                return self::FAILURE;
            }

            $this->fromMigration = true;
        } else {
            $this->askFields();
            $this->askIdType();
        }

        $this->askLayers();
        $this->resolveOptInFlags();

        if ($this->withRelations) {
            $this->askRelations();
        }

        if (! $this->showSummaryAndConfirm()) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->info("🏗  Creating domain: {$this->domainPath}");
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
            ->map(fn ($f) => "            '{$f['name']}' => \$this->{$f['name']},")
            ->implode("\n");

        $this->putFile("{$dir}/{$this->dn}Resource.php", <<<PHP
<?php

namespace {$namespace};

use {$modelClass};
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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

        $this->line('  ✓ Admin Resource: <info>'.str_replace(base_path().'/', '', "{$dir}/{$this->dn}Resource.php").'</info>');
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

    private function putFile(string $path, string $content): void
    {
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (file_exists($path)) {
            $this->warn('  ⏭  Already exists: '.str_replace(base_path().'/', '', $path));

            return;
        }

        file_put_contents($path, $content);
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
            default => 'string',
        };
    }

    private function isValidDomainName(string $raw): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_-]*(?:[\/\\\\][A-Za-z][A-Za-z0-9_-]*)*$/', $raw) === 1;
    }

    private function hasField(string $name): bool
    {
        return collect($this->fields)->contains(fn (array $field) => $field['name'] === $name);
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
