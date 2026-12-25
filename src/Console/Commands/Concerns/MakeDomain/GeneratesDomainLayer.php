<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain;

use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\MakeDomainCommand;

/**
 * The domain side of the scaffold: model, migration, DTO, actions, events, listeners, query.
 *
 * Part of {@see MakeDomainCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait GeneratesDomainLayer
{
    private function createModel(): void
    {
        $path = $this->modelPath();

        if ($this->fileExists($path)) {
            $this->skipFile($path, "Model already exists: {$this->domainPath}");

            return;
        }

        $this->runModelGenerators();

        $fillable = collect($this->columnFields())->map(fn ($f) => "        '{$f['name']}',")->implode("\n");
        $tableProperty = $this->modelTable() === Str::snake($this->dnPlural)
            ? ''
            : "\n    protected \$table = '{$this->modelTable()}';\n";
        $softDeleteImport = $this->withSoftDeletes ? "\nuse Illuminate\\Database\\Eloquent\\SoftDeletes;" : '';
        $softDeleteTrait = $this->withSoftDeletes ? "\n    use SoftDeletes;" : '';

        [$idImport, $idTrait, $idMeta] = match ($this->idType) {
            'uuid' => [
                "\nuse Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;",
                "\n    use HasUuids;\n",
                "\n    protected \$keyType = 'string';\n\n    public \$incrementing = false;\n",
            ],
            'ulid' => [
                "\nuse Illuminate\\Database\\Eloquent\\Concerns\\HasUlids;",
                "\n    use HasUlids;\n",
                "\n    protected \$keyType = 'string';\n\n    public \$incrementing = false;\n",
            ],
            default => ['', '', ''],
        };

        $translatable = $this->fieldsOfType('translatable');
        $hasMedia = $this->fieldsOfType('media') !== [];

        $fieldImports = ($hasMedia ? "\nuse Lvntr\\StarterKit\\Traits\\HasMediaCollections;\nuse Spatie\\MediaLibrary\\HasMedia;" : '')
            .($translatable !== [] ? "\nuse Spatie\\Translatable\\HasTranslations;" : '');
        $fieldTraits = ($hasMedia ? "\n    use HasMediaCollections;" : '')
            .($translatable !== [] ? "\n    use HasTranslations;" : '');
        $implements = $hasMedia ? ' implements HasMedia' : '';
        $fieldProperties = '';

        if ($translatable !== []) {
            $names = collect($translatable)->map(fn (string $name) => "'{$name}'")->implode(', ');
            $fieldProperties .= "\n    /** @var list<string> */\n    public array \$translatable = [{$names}];\n";
        }

        $hidden = [...($this->hasField('password') ? ['password'] : []), ...array_unique($this->secretColumns), ...($hasMedia ? ['media'] : [])];

        if ($hidden !== []) {
            $why = $hasMedia ? "     * Files are sent as {field}_media; the raw relation would add disk and path details.\n     *\n" : '';
            $names = collect($hidden)->map(fn (string $name) => "'{$name}'")->implode(', ');
            $fieldProperties .= "\n    /**\n{$why}     * @var list<string>\n     */\n    protected \$hidden = [{$names}];\n";
        }

        $casts = collect($this->plainFields())
            ->mapWithKeys(fn (array $field): array => [$field['name'] => $this->castOf($field)])
            ->filter()
            ->map(fn (string $cast, string $name): string => "            '{$name}' => '{$cast}',")
            ->implode("\n");

        if ($casts !== '') {
            $fieldProperties .= "\n    /**\n     * @return array<string, string>\n     */\n    protected function casts(): array\n    {\n        return [\n{$casts}\n        ];\n    }\n";
        }

        $stub = "<?php\n\nnamespace {$this->modelNamespace()};\n\n"
            ."use Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\n"
            ."use Illuminate\\Database\\Eloquent\\Model;{$idImport}{$softDeleteImport}{$fieldImports}\n\n"
            ."class {$this->dn} extends Model{$implements}\n{\n"
            ."    /** @use HasFactory<\\Database\\Factories\\{$this->domainNamespace}Factory> */\n"
            ."    use HasFactory;{$idTrait}{$fieldTraits}{$softDeleteTrait}{$idMeta}\n"
            ."{$tableProperty}"
            ."    /**\n"
            ."     * @var list<string>\n"
            ."     */\n"
            ."    protected \$fillable = [\n"
            ."{$fillable}\n"
            ."    ];\n"
            ."{$fieldProperties}"
            ."}\n";

        $this->writeFile($path, $stub);
        $this->step("  ✓ Model: <info>app/Models/{$this->domainPath}.php</info>");
        $this->step($this->fromMigration ? '  ✓ Factory created (migration already exists)' : '  ✓ Migration + Factory created');
    }

    /**
     * Cast that gives a field the type its DTO and its form use. A json field stays the
     * text the form edits, and a date the text its input reads back.
     *
     * @param  array{name: string, type: string, nullable?: bool, hasDefault?: bool, wide?: bool}  $field
     */
    private function castOf(array $field): ?string
    {
        if ($field['name'] === 'password') {
            return 'hashed';
        }

        // The related model decides what a key is.
        if (isset($this->foreignKeys[$field['name']])) {
            return null;
        }

        return match ($field['type']) {
            'boolean' => 'boolean',
            'integer', 'bigInteger' => 'integer',
            'float' => 'float',
            // A wide decimal and an unsigned BIGINT can exceed a PHP number: no cast, no rounding.
            'decimal' => ($field['wide'] ?? false) ? null : 'float',
            default => null,
        };
    }

    private function populateMigration(): void
    {
        $path = $this->findMigration();

        if ($path === null) {
            $this->warn('  ⏭  Migration file not found, create manually.');

            return;
        }

        $idColumn = match ($this->idType) {
            'uuid' => "            \$table->uuid('id')->primary();",
            'ulid' => "            \$table->ulid('id')->primary();",
            default => '            $table->id();',
        };

        // applyRelationsToMigration() adds the foreign keys, with their constraint.
        $fieldColumns = collect($this->columnFields())
            ->reject(fn (array $f): bool => isset($this->foreignKeys[$f['name']]))
            ->map(fn ($f) => $this->buildMigrationColumn($f))
            ->implode("\n");

        $tableName = $this->dnPSnake;
        $softDeleteColumn = $this->withSoftDeletes ? "            \$table->softDeletes();\n" : '';

        $content = "<?php\n\n"
            ."use Illuminate\\Database\\Migrations\\Migration;\n"
            ."use Illuminate\\Database\\Schema\\Blueprint;\n"
            ."use Illuminate\\Support\\Facades\\Schema;\n\n"
            ."return new class extends Migration\n"
            ."{\n"
            ."    public function up(): void\n"
            ."    {\n"
            ."        Schema::create('{$tableName}', function (Blueprint \$table) {\n"
            ."{$idColumn}\n"
            ."{$fieldColumns}\n"
            ."            \$table->timestamps();\n"
            ."{$softDeleteColumn}"
            ."        });\n"
            ."    }\n\n"
            ."    public function down(): void\n"
            ."    {\n"
            ."        Schema::dropIfExists('{$tableName}');\n"
            ."    }\n"
            ."};\n";

        $this->writeFile($path, $content);
        $this->step('  ✓ Migration dolduruldu: <info>'.basename($path).'</info>');
    }

    private function buildMigrationColumn(array $field): string
    {
        $name = $field['name'];

        $col = match ($field['type']) {
            'string' => "\$table->string('{$name}')",
            'integer' => "\$table->integer('{$name}')",
            'bigInteger' => "\$table->bigInteger('{$name}')",
            'unsignedBigInteger' => "\$table->unsignedBigInteger('{$name}')",
            'float' => "\$table->float('{$name}')",
            'decimal' => "\$table->decimal('{$name}', 10, 2)",
            'boolean' => "\$table->boolean('{$name}')",
            'text' => "\$table->text('{$name}')",
            'longText' => "\$table->longText('{$name}')",
            'json', 'translatable' => "\$table->json('{$name}')",
            'date' => "\$table->date('{$name}')",
            'dateTime' => "\$table->dateTime('{$name}')",
            'timestamp' => "\$table->timestamp('{$name}')",
            default => "\$table->string('{$name}')",
        };

        return "            {$col};";
    }

    private function createDTO(): void
    {
        $path = "{$this->domainBasePath()}/DTOs/{$this->dn}DTO.php";
        $namespace = $this->domainClassNamespace('DTOs');

        $params = collect($this->fields)->map(fn ($f) => '        public '.($this->isNullable($f) ? '?' : '')."{$this->phpType($f['type'])} \${$f['name']},")->implode("\n");
        $from = collect($this->fields)->map(fn ($f) => "            {$f['name']}: ".($f['type'] === 'media'
            ? "array_key_exists('{$f['name']}', \$data) ? (\$data['{$f['name']}'] ?? []) : null,"
            : "\$data['{$f['name']}']".($this->isNullable($f) ? ' ?? null,' : ',')))->implode("\n");
        $to = collect($this->columnFields())->map(fn ($f) => "            '{$f['name']}' => \$this->{$f['name']},")->implode("\n");

        $uploadImport = $this->fieldsOfType('media') === [] ? '' : "\nuse Illuminate\\Http\\UploadedFile;";
        $paramDocs = collect($this->fields)
            ->map(fn ($f) => match ($f['type']) {
                'translatable' => "     * @param  array<string, string|null>  \${$f['name']}  locale => text",
                'media' => "     * @param  array<int, UploadedFile|int|string>|null  \${$f['name']}  ids to keep and new files; null leaves the files alone, [] removes all",
                default => null,
            })
            ->filter()
            ->implode("\n");
        $constructorDoc = $paramDocs === '' ? '' : "    /**\n{$paramDocs}\n     */\n";

        $stub = <<<PHP
<?php

namespace {$namespace};

use App\Domain\Shared\DTOs\BaseDTO;{$uploadImport}

/**
 * Data Transfer Object for {$this->dn}.
 */
readonly class {$this->dn}DTO extends BaseDTO
{
{$constructorDoc}    public function __construct(
{$params}
    ) {}

    /**
     * @param  array<string, mixed>  \$data
     */
    public static function fromArray(array \$data): static
    {
        return new static(
{$from}
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
{$to}
        ];
    }
}
PHP;

        $this->putFile($path, $stub);
        $this->step("  ✓ DTO: <info>app/Domain/{$this->domainPath}/DTOs/{$this->dn}DTO.php</info>");
    }

    private function createActions(): void
    {
        $dir = "{$this->domainBasePath()}/Actions";
        $ev = $this->withEvents;
        $v = $this->dnSnake;
        $namespace = $this->domainClassNamespace('Actions');
        $dtoNamespace = $this->domainClassNamespace('DTOs');
        $eventsNamespace = $this->domainClassNamespace('Events');
        $modelClass = $this->modelClass();

        // ── CREATE ────────────────────────────────────────────────────
        $cimp = $ev ? "\nuse {$eventsNamespace}\\{$this->dn}Created;" : '';
        $dbImport = '';
        $createBody = "\$model = {$this->dn}::create(\$dto->toArray());";
        $updateBody = '$model->update($data);';
        $media = $this->fieldsOfType('media');

        if ($media !== []) {
            $dbImport = "\nuse Illuminate\\Support\\Facades\\DB;";
            $sync = fn (string $indent): string => collect($media)
                ->map(fn (string $name) => "\n\n{$indent}if (\$dto->{$name} !== null) {\n{$indent}    \$model->syncMediaCollection('{$name}', \$dto->{$name});\n{$indent}}")
                ->implode('');

            $createBody = "\$model = DB::transaction(function () use (\$dto): {$this->dn} {\n            {$createBody}"
                .$sync('            ')
                ."\n\n            return \$model->load('media');\n        });";
            // A removed file leaves the disk after the commit, so a failed upload rolls everything back.
            $updateBody = "DB::transaction(function () use (\$model, \$dto, \$data): void {\n            {$updateBody}"
                .$sync('            ')
                ."\n        });\n";
        }

        $cdisp = $ev ? "\n\n        {$this->dn}Created::dispatch(\$model, auth()->id());" : '';

        $this->putFile("{$dir}/Create{$this->dn}Action.php", <<<PHP
<?php

namespace {$namespace};

use App\Domain\Shared\Actions\BaseAction;
use {$dtoNamespace}\\{$this->dn}DTO;{$cimp}
use {$modelClass};{$dbImport}

/**
 * Action: Create a new {$this->dnSnake}.
 */
class Create{$this->dn}Action extends BaseAction
{
    public function execute({$this->dn}DTO \$dto): {$this->dn}
    {
        {$createBody}{$cdisp}

        return \$model;
    }
}
PHP);

        // ── UPDATE ────────────────────────────────────────────────────
        // The `hashed` cast refuses a hash made with other hashing settings.
        $keepPassword = $this->hasField('password') ? <<<'KEEP'


        // An unchanged password comes back as the stored hash.
        if ($data['password'] === $model->password) {
            unset($data['password']);
        }
KEEP.($ev ? "\n" : '') : '';
        $uimp = $ev ? "\nuse {$eventsNamespace}\\{$this->dn}Updated;" : '';
        $utrack = match (true) {
            ! $ev => '',
            $this->fieldsOfType('translatable') === [] => <<<'TRACK'

        $changedFields = array_keys($model->fill($data)->getDirty());
TRACK,
            // An empty text is stored but not returned by getTranslations(), so it is compared as ''.
            default => <<<'TRACK'

        $filled = (clone $model)->fill($data);
        $changedFields = array_keys(array_filter(
            $data,
            fn ($value, $key) => $model->isTranslatableAttribute($key)
                ? array_diff_assoc(array_map(strval(...), $value), $model->getTranslations($key) + array_fill_keys(array_keys($value), '')) !== []
                : $filled->isDirty($key),
            ARRAY_FILTER_USE_BOTH,
        ));
TRACK,
        };
        $udisp = $ev ? "\n\n        if (! empty(\$changedFields)) {\n            {$this->dn}Updated::dispatch(\$model, \$changedFields, auth()->id());\n        }" : '';

        $this->putFile("{$dir}/Update{$this->dn}Action.php", <<<PHP
<?php

namespace {$namespace};

use App\Domain\Shared\Actions\BaseAction;
use {$dtoNamespace}\\{$this->dn}DTO;{$uimp}
use {$modelClass};{$dbImport}

/**
 * Action: Update an existing {$this->dnSnake}.
 */
class Update{$this->dn}Action extends BaseAction
{
    public function execute({$this->dn} \$model, {$this->dn}DTO \$dto): {$this->dn}
    {
        \$data = \$dto->toArray();{$keepPassword}{$utrack}

        {$updateBody}
        \$model->refresh();{$udisp}

        return \$model;
    }
}
PHP);

        // ── DELETE ────────────────────────────────────────────────────
        $dimp = $ev ? "\nuse {$eventsNamespace}\\{$this->dn}Deleted;" : '';

        if ($ev) {
            $emailField = $this->hasField('email') ? "\n        \${$v}Email = \${$v}->email;" : '';
            $deletedDispatchArgs = $this->hasField('email')
                ? "\${$v}Id, \${$v}Email, auth()->id()"
                : "\${$v}Id, auth()->id()";
            $dbody = <<<BODY
        \${$v}Id = \${$v}->id;{$emailField}

        \$result = (bool) \${$v}->delete();

        if (\$result) {
            {$this->dn}Deleted::dispatch({$deletedDispatchArgs});
        }

        return \$result;
BODY;
        } else {
            $dbody = "        return (bool) \${$v}->delete();";
        }

        $this->putFile("{$dir}/Delete{$this->dn}Action.php", <<<PHP
<?php

namespace {$namespace};

use App\Domain\Shared\Actions\BaseAction;{$dimp}
use {$modelClass};

/**
 * Action: Delete a {$this->dnSnake}.
 */
class Delete{$this->dn}Action extends BaseAction
{
    public function execute({$this->dn} \${$v}): bool
    {
{$dbody}
    }
}
PHP);

        $this->step('  ✓ Actions: <info>Create, Update, Delete</info>');
    }

    private function createEvents(): void
    {
        $dir = "{$this->domainBasePath()}/Events";
        $v = $this->dnSnake;
        $namespace = $this->domainClassNamespace('Events');
        $modelClass = $this->modelClass();

        $this->putFile("{$dir}/{$this->dn}Created.php", <<<PHP
<?php

namespace {$namespace};

use {$modelClass};
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class {$this->dn}Created
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly {$this->dn} \${$v},
        public readonly int|string|null \$performedBy = null,
    ) {}
}
PHP);

        $this->putFile("{$dir}/{$this->dn}Updated.php", <<<PHP
<?php

namespace {$namespace};

use {$modelClass};
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class {$this->dn}Updated
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly {$this->dn} \${$v},
        /** @var array<string> */
        public readonly array \$changedFields = [],
        public readonly int|string|null \$performedBy = null,
    ) {}
}
PHP);

        $idType = $this->idType === 'id' ? 'int' : 'int|string';
        $emailType = collect($this->fields)->contains(fn (array $field): bool => $field['name'] === 'email' && $this->isNullable($field)) ? '?string' : 'string';
        $deletedEventArgs = $this->hasField('email')
            ? "        public readonly {$idType} \${$v}Id,\n        public readonly {$emailType} \${$v}Email,\n        public readonly int|string|null \$performedBy = null,"
            : "        public readonly {$idType} \${$v}Id,\n        public readonly int|string|null \$performedBy = null,";

        $this->putFile("{$dir}/{$this->dn}Deleted.php", <<<PHP
<?php

namespace {$namespace};

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class {$this->dn}Deleted
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
{$deletedEventArgs}
    ) {}
}
PHP);

        $this->step('  ✓ Events: <info>Created, Updated, Deleted</info>');
    }

    private function createListeners(): void
    {
        $dir = "{$this->domainBasePath()}/Listeners";
        $v = $this->dnSnake;
        $idProperty = "{$v}Id";
        $emailLogLine = $this->hasField('email') ? "\n            'email' => \$event->{$v}Email," : '';
        $namespace = $this->domainClassNamespace('Listeners');
        $eventsNamespace = $this->domainClassNamespace('Events');

        foreach (['Created', 'Updated', 'Deleted'] as $event) {
            $logData = match ($event) {
                'Created' => "[\n            '{$this->dnSnake}_id' => \$event->{$v}->id,{$emailLogLine}\n            'created_by' => \$event->performedBy,\n        ]",
                'Updated' => "[\n            '{$this->dnSnake}_id' => \$event->{$v}->id,{$emailLogLine}\n            'changed_fields' => \$event->changedFields,\n            'updated_by' => \$event->performedBy,\n        ]",
                'Deleted' => "[\n            '{$this->dnSnake}_id' => \$event->{$idProperty},{$emailLogLine}\n            'deleted_by' => \$event->performedBy,\n        ]",
            };

            $this->putFile("{$dir}/Log{$this->dn}{$event}.php", <<<PHP
<?php

namespace {$namespace};

use {$eventsNamespace}\\{$this->dn}{$event};
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Log;

class Log{$this->dn}{$event} implements ShouldQueueAfterCommit
{
    public function handle({$this->dn}{$event} \$event): void
    {
        Log::channel('stack')->info('{$this->dn} {$event}', {$logData});
    }
}
PHP);
        }

        $this->step('  ✓ Listeners: <info>LogCreated, LogUpdated, LogDeleted</info>');
    }

    private function createDatatableQuery(): void
    {
        $dir = "{$this->domainBasePath()}/Queries";
        $namespace = $this->domainClassNamespace('Queries');
        $modelClass = $this->modelClass();
        $resourceNs = $this->adminResourceNamespace();

        $fields = $this->datatableFields();
        $list = fn (string $use, array $before, array $after = []): string => implode(', ', [...$before, ...array_column($fields, $use), ...$after]);
        $searchable = $list('search', ["'id'"]);
        $sortable = $list('sort', ["'id'"], ["'created_at'"]);
        $columns = $list('column', [], in_array('created_at', array_column($this->fields, 'name'), true) ? [] : ["['key' => 'created_at', 'label' => 'sk-common.created_at']"]);

        // The table shows every published column, and --no-vue-fields asks for only the id.
        if (! $this->withVueFields) {
            $columns = "'id'";
        }

        $kitImports = $this->fieldsOfType('translatable') === []
            ? ''
            : "\nuse Lvntr\\StarterKit\\Support\\ContentLocales;\nuse Lvntr\\StarterKit\\Support\\TranslatableQueryHelpers;";

        $table = <<<PHP
        return DatatableQueryBuilder::for({$this->dn}::query())
            ->searchable([{$searchable}])
            ->sortable([{$sortable}])
PHP;

        if ($this->withExport) {
            $exportImports = "\nuse Lvntr\\StarterKit\\Http\\Responses\\DatatableQueryBuilder as PackageDatatableQueryBuilder;{$kitImports}"
                ."\nuse Symfony\\Component\\HttpFoundation\\StreamedResponse;";
            $methods = <<<PHP
    public function response(): ApiResponse
    {
        return \$this->builder()->response();
    }

    /**
     * Stream the table as a CSV download, with the same filters and sort as response().
     */
    public function export(): StreamedResponse
    {
        return \$this->builder()->export('{$this->dnPSnake}');
    }

    /**
     * The table definition. Typed to the package class because
     * DatatableQueryBuilder::for() returns that class, not the App\ one.
     */
    public function builder(): PackageDatatableQueryBuilder
    {
{$table}
            ->columns([{$columns}])
            ->filterable([])
            ->defaultSort('-created_at')
            ->resource({$this->dn}Resource::class);
    }
PHP;
        } else {
            $exportImports = $kitImports;
            $methods = <<<PHP
    public function response(): ApiResponse
    {
{$table}
            ->filterable([])
            ->defaultSort('-created_at')
            ->resource({$this->dn}Resource::class)
            ->response();
    }
PHP;
        }

        $this->putFile("{$dir}/{$this->dn}DatatableQuery.php", <<<PHP
<?php

namespace {$namespace};

use {$resourceNs}\\{$this->dn}Resource;
use App\Http\Responses\ApiResponse;
use App\Http\Responses\DatatableQueryBuilder;
use {$modelClass};{$exportImports}

class {$this->dn}DatatableQuery
{
{$methods}
}
PHP);

        $this->step("  ✓ DatatableQuery: <info>app/Domain/{$this->domainPath}/Queries/{$this->dn}DatatableQuery.php</info>");
    }

    /**
     * How each field appears in the datatable query, as PHP source: the one source
     * of its searchable(), sortable() and columns() lists.
     *
     * @return list<array{search: string, sort: string, column: string}>
     */
    private function datatableFields(): array
    {
        return collect($this->columnFields())
            // A foreign key is a bare id, which says nothing in a table.
            ->reject(fn (array $field): bool => $field['name'] === 'password' || isset($this->foreignKeys[$field['name']]))
            ->map(fn (array $field): array => $field['type'] === 'translatable'
                ? [
                    'search' => $this->translatableSearch($field['name']),
                    'sort' => "TranslatableQueryHelpers::currentSort('{$field['name']}')",
                    'column' => "['key' => '{$field['name']}_current', 'label' => '{$this->attributeLabel($field['name'])}']",
                ]
                : array_fill_keys(['search', 'sort', 'column'], "'{$field['name']}'"))
            ->values()
            ->all();
    }

    /** searchable() entry of a translatable column: its text in every language, not the raw JSON. */
    private function translatableSearch(string $name): string
    {
        return "...array_map(fn (string \$locale): string => \"{$name}->{\$locale}\", ContentLocales::keys())";
    }

    private function registerInServiceProvider(): void
    {
        if (! $this->withEvents) {
            return;
        }

        $path = app_path('Providers/DomainServiceProvider.php');
        $eventsNamespace = $this->domainClassNamespace('Events');
        $listenersNamespace = $this->domainClassNamespace('Listeners');
        $createdEventAlias = $this->providerAlias('Created');
        $updatedEventAlias = $this->providerAlias('Updated');
        $deletedEventAlias = $this->providerAlias('Deleted');
        $logCreatedAlias = $this->providerAlias('LogCreated');
        $logUpdatedAlias = $this->providerAlias('LogUpdated');
        $logDeletedAlias = $this->providerAlias('LogDeleted');

        if (! $this->fileExists($path)) {
            $this->warn('  ⏭  DomainServiceProvider not found');

            return;
        }

        $content = $this->readFile($path);
        $imports = [
            "use {$eventsNamespace}\\{$this->dn}Created as {$createdEventAlias};",
            "use {$eventsNamespace}\\{$this->dn}Deleted as {$deletedEventAlias};",
            "use {$eventsNamespace}\\{$this->dn}Updated as {$updatedEventAlias};",
            "use {$listenersNamespace}\\Log{$this->dn}Created as {$logCreatedAlias};",
            "use {$listenersNamespace}\\Log{$this->dn}Deleted as {$logDeletedAlias};",
            "use {$listenersNamespace}\\Log{$this->dn}Updated as {$logUpdatedAlias};",
            'use Illuminate\Support\Facades\Event;',
        ];

        // Each import goes above the previous one, so the reverse keeps this order.
        foreach (array_reverse($imports) as $import) {
            $content = $this->ensureUseImport($content, $import);
        }

        $eventLines = [
            "        // ── {$this->domainPath} Events ─────────────────────────────────────────────",
            "        Event::listen({$createdEventAlias}::class, {$logCreatedAlias}::class);",
            "        Event::listen({$updatedEventAlias}::class, {$logUpdatedAlias}::class);",
            "        Event::listen({$deletedEventAlias}::class, {$logDeletedAlias}::class);",
        ];

        $content = $this->ensureBootLines($content, $eventLines);

        $this->writeFile($path, $content);
        $this->step('  ✓ DomainServiceProvider: <info>events registered</info>');
    }
}
