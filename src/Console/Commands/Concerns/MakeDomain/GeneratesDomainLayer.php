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

        if (file_exists($path)) {
            $this->warn("  ⏭  Model already exists: {$this->domainPath}");

            return;
        }

        $this->callSilently('make:model', ['name' => $this->domainPath, '-f' => true]);

        if (! $this->fromMigration) {
            $this->callSilently('make:migration', ['name' => "create_{$this->dnPSnake}_table", '--create' => $this->dnPSnake]);
        }

        $fillable = collect($this->fields)->map(fn ($f) => "        '{$f['name']}',")->implode("\n");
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

        $stub = "<?php\n\nnamespace {$this->modelNamespace()};\n\n"
            ."use Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\n"
            ."use Illuminate\\Database\\Eloquent\\Model;{$idImport}{$softDeleteImport}\n\n"
            ."class {$this->dn} extends Model\n{\n"
            ."    /** @use HasFactory<\\Database\\Factories\\{$this->domainNamespace}Factory> */\n"
            ."    use HasFactory;{$idTrait}{$softDeleteTrait}{$idMeta}\n"
            ."{$tableProperty}"
            ."    /**\n"
            ."     * @var list<string>\n"
            ."     */\n"
            ."    protected \$fillable = [\n"
            ."{$fillable}\n"
            ."    ];\n"
            ."}\n";

        file_put_contents($path, $stub);
        $this->line("  ✓ Model: <info>app/Models/{$this->domainPath}.php</info>");
        $this->line($this->fromMigration ? '  ✓ Factory created (migration already exists)' : '  ✓ Migration + Factory created');
    }

    private function populateMigration(): void
    {
        $pattern = database_path('migrations/*_create_'.$this->dnPSnake.'_table.php');
        $files = glob($pattern);

        if (empty($files)) {
            $this->warn('  ⏭  Migration file not found, create manually.');

            return;
        }

        $path = end($files);

        $idColumn = match ($this->idType) {
            'uuid' => "            \$table->uuid('id')->primary();",
            'ulid' => "            \$table->ulid('id')->primary();",
            default => '            $table->id();',
        };

        $fieldColumns = collect($this->fields)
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

        file_put_contents($path, $content);
        $this->line('  ✓ Migration dolduruldu: <info>'.basename($path).'</info>');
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
            'json' => "\$table->json('{$name}')",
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

        $params = collect($this->fields)->map(fn ($f) => "        public {$this->phpType($f['type'])} \${$f['name']},")->implode("\n");
        $from = collect($this->fields)->map(fn ($f) => "            {$f['name']}: \$data['{$f['name']}'],")->implode("\n");
        $to = collect($this->fields)->map(fn ($f) => "            '{$f['name']}' => \$this->{$f['name']},")->implode("\n");

        $stub = <<<PHP
<?php

namespace {$namespace};

use App\Domain\Shared\DTOs\BaseDTO;

/**
 * Data Transfer Object for {$this->dn}.
 */
readonly class {$this->dn}DTO extends BaseDTO
{
    public function __construct(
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
        $this->line("  ✓ DTO: <info>app/Domain/{$this->domainPath}/DTOs/{$this->dn}DTO.php</info>");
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
        $cdisp = $ev ? "\n\n        {$this->dn}Created::dispatch(\$model, auth()->id());" : '';

        $this->putFile("{$dir}/Create{$this->dn}Action.php", <<<PHP
<?php

namespace {$namespace};

use App\Domain\Shared\Actions\BaseAction;
use {$dtoNamespace}\\{$this->dn}DTO;{$cimp}
use {$modelClass};

/**
 * Action: Create a new {$this->dnSnake}.
 */
class Create{$this->dn}Action extends BaseAction
{
    public function execute({$this->dn}DTO \$dto): {$this->dn}
    {
        \$model = {$this->dn}::create(\$dto->toArray());{$cdisp}

        return \$model;
    }
}
PHP);

        // ── UPDATE ────────────────────────────────────────────────────
        $uimp = $ev ? "\nuse {$eventsNamespace}\\{$this->dn}Updated;" : '';
        $utrack = $ev ? <<<'TRACK'

        $changedFields = array_keys(array_filter(
            $data,
            fn ($value, $key) => $model->getAttribute($key) !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));
TRACK : '';
        $udisp = $ev ? "\n\n        if (! empty(\$changedFields)) {\n            {$this->dn}Updated::dispatch(\$model, \$changedFields, auth()->id());\n        }" : '';

        $this->putFile("{$dir}/Update{$this->dn}Action.php", <<<PHP
<?php

namespace {$namespace};

use App\Domain\Shared\Actions\BaseAction;
use {$dtoNamespace}\\{$this->dn}DTO;{$uimp}
use {$modelClass};

/**
 * Action: Update an existing {$this->dnSnake}.
 */
class Update{$this->dn}Action extends BaseAction
{
    public function execute({$this->dn} \$model, {$this->dn}DTO \$dto): {$this->dn}
    {
        \$data = \$dto->toArray();{$utrack}

        \$model->update(\$data);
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

        $this->line('  ✓ Actions: <info>Create, Update, Delete</info>');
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
        $deletedEventArgs = $this->hasField('email')
            ? "        public readonly {$idType} \${$v}Id,\n        public readonly string \${$v}Email,\n        public readonly int|string|null \$performedBy = null,"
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

        $this->line('  ✓ Events: <info>Created, Updated, Deleted</info>');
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
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

class Log{$this->dn}{$event} implements ShouldQueue
{
    public function handle({$this->dn}{$event} \$event): void
    {
        Log::channel('stack')->info('{$this->dn} {$event}', {$logData});
    }
}
PHP);
        }

        $this->line('  ✓ Listeners: <info>LogCreated, LogUpdated, LogDeleted</info>');
    }

    private function createDatatableQuery(): void
    {
        $dir = "{$this->domainBasePath()}/Queries";
        $namespace = $this->domainClassNamespace('Queries');
        $modelClass = $this->modelClass();
        $resourceNs = $this->adminResourceNamespace();

        $fieldNames = collect($this->fields)->map(fn ($f) => "'{$f['name']}'")->implode(', ');
        $sortableFields = collect($this->fields)->map(fn ($f) => "'{$f['name']}'")->implode(', ');

        $this->putFile("{$dir}/{$this->dn}DatatableQuery.php", <<<PHP
<?php

namespace {$namespace};

use {$resourceNs}\\{$this->dn}Resource;
use App\Http\Responses\ApiResponse;
use App\Http\Responses\DatatableQueryBuilder;
use {$modelClass};

class {$this->dn}DatatableQuery
{
    public function response(): ApiResponse
    {
        return DatatableQueryBuilder::for({$this->dn}::query())
            ->searchable(['id', {$fieldNames}])
            ->sortable(['id', {$sortableFields}, 'created_at'])
            ->filterable([])
            ->defaultSort('-created_at')
            ->resource({$this->dn}Resource::class)
            ->response();
    }
}
PHP);

        $this->line("  ✓ DatatableQuery: <info>app/Domain/{$this->domainPath}/Queries/{$this->dn}DatatableQuery.php</info>");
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

        if (! file_exists($path)) {
            $this->warn('  ⏭  DomainServiceProvider not found');

            return;
        }

        $content = file_get_contents($path);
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

        file_put_contents($path, $content);
        $this->line('  ✓ DomainServiceProvider: <info>events registered</info>');
    }
}
