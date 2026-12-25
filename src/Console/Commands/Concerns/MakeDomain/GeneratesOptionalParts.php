<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\MakeDomainCommand;
use ReflectionClass;
use Throwable;

/**
 * The opt-in parts: policy, factory, seeder, test, permissions and relations.
 *
 * Part of {@see MakeDomainCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait GeneratesOptionalParts
{
    private function createPolicy(): void
    {
        $dir = app_path('Policies');
        $path = "{$dir}/{$this->dn}Policy.php";
        $modelClass = $this->modelClass();
        $modelNamespace = "App\\Models\\{$this->domainNamespace}";

        $stub = <<<PHP
<?php

namespace App\Policies;

use App\Models\User;
use {$modelNamespace};
use Illuminate\Auth\Access\HandlesAuthorization;

class {$this->dn}Policy
{
    use HandlesAuthorization;

    public function viewAny(User \$user): bool
    {
        return \$user->can('{$this->dnPSnake}.read');
    }

    public function view(User \$user, {$this->dn} \${$this->dnSnake}): bool
    {
        return \$user->can('{$this->dnPSnake}.read');
    }

    public function create(User \$user): bool
    {
        return \$user->can('{$this->dnPSnake}.create');
    }

    public function update(User \$user, {$this->dn} \${$this->dnSnake}): bool
    {
        return \$user->can('{$this->dnPSnake}.update');
    }

    public function delete(User \$user, {$this->dn} \${$this->dnSnake}): bool
    {
        return \$user->can('{$this->dnPSnake}.delete');
    }
}
PHP;

        $this->putFile($path, $stub);
        $this->step("  ✓ Policy: <info>app/Policies/{$this->dn}Policy.php</info>");
    }

    private function createFactory(): void
    {
        $path = database_path("factories/{$this->domainPath}Factory.php");
        // Mirrors the model's sub-namespace: Laravel resolves the factory of
        // App\Models\School\Student as Database\Factories\School\StudentFactory.
        $factoryNamespace = rtrim('Database\\Factories\\'.$this->domainDirectoryNamespace(), '\\');
        $modelNamespace = "App\\Models\\{$this->domainNamespace}";

        $fakeFields = collect($this->columnFields())
            ->map(fn ($f) => "            '{$f['name']}' => ".(isset($this->foreignKeys[$f['name']])
                ? "\\{$this->relatedClass($this->foreignKeys[$f['name']])}::factory()"
                : $this->fakeExpression($f)).',')
            ->implode("\n");
        $localesImport = $this->fieldsOfType('translatable') === [] ? '' : "\nuse Lvntr\\StarterKit\\Support\\ContentLocales;";

        $stub = <<<PHP
<?php

namespace {$factoryNamespace};

use {$modelNamespace};
use Illuminate\Database\Eloquent\Factories\Factory;{$localesImport}

/**
 * @extends Factory<{$this->dn}>
 */
class {$this->dn}Factory extends Factory
{
    protected \$model = {$this->dn}::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
{$fakeFields}
        ];
    }
}
PHP;

        // make:model -f already generated a default factory; --with-factory
        // overwrites it with a field-aware version.
        $this->writeFile($path, $stub);
        $this->step("  ✓ Factory: <info>database/factories/{$this->domainPath}Factory.php</info>");
        $this->warnAboutEmptyRelatedFactories();
    }

    /** The generated factory creates its related records, which fails on a required column nobody fills. */
    private function warnAboutEmptyRelatedFactories(): void
    {
        foreach (array_unique($this->foreignKeys) as $related) {
            $class = $this->relatedClass($related);

            if (! is_subclass_of($class, Model::class)) {
                continue;
            }

            if (! method_exists($class, 'factory') || $this->factoryIsEmpty($class)) {
                $this->warn("  ⚠  {$this->dn}Factory creates a {$related}, but {$related} has no factory that fills its columns. Complete that factory before you use this one.");
            }
        }
    }

    /**
     * Whether the model's factory is missing or the one Laravel generates, which
     * fills nothing. The factory is read, never created: its configure() and
     * definition() may write records, even in a dry run.
     *
     * @param  class-string<Model>  $class
     */
    private function factoryIsEmpty(string $class): bool
    {
        $model = new ReflectionClass($class);
        $trait = (new ReflectionClass(HasFactory::class))->getFileName();

        foreach (['factory', 'newFactory'] as $method) {
            if (! $model->hasMethod($method) || $model->getMethod($method)->getFileName() !== $trait) {
                // The model builds its factory itself; which one cannot be told without running it.
                return false;
            }
        }

        try {
            // The order of HasFactory::newFactory().
            $useFactory = $model->getAttributes(UseFactory::class)[0] ?? null;
            $factory = $model->getStaticPropertyValue('factory', null)
                ?? $useFactory?->newInstance()->factoryClass
                ?? Factory::resolveFactoryName($class);
        } catch (Throwable) {
            // The application's own name resolver does not know the model.
            return true;
        }

        if (! class_exists($factory)) {
            return true;
        }

        $file = (new ReflectionClass($factory))->getFileName();

        return $file !== false && is_file($file)
            && preg_match('/function\s+definition\s*\([^{]*\{\s*return\s*\[\s*\];/', php_strip_whitespace($file)) === 1;
    }

    private function createSeeder(): void
    {
        $path = database_path("seeders/{$this->dn}Seeder.php");
        $modelNamespace = "App\\Models\\{$this->domainNamespace}";

        $stub = <<<PHP
<?php

namespace Database\Seeders;

use {$modelNamespace};
use Illuminate\Database\Seeder;

class {$this->dn}Seeder extends Seeder
{
    public function run(): void
    {
        {$this->dn}::factory()->count(10)->create();
    }
}
PHP;

        $this->putFile($path, $stub);
        $this->step("  ✓ Seeder: <info>database/seeders/{$this->dn}Seeder.php</info>");
    }

    private function createTest(): void
    {
        $path = base_path("tests/Feature/{$this->domainPath}Test.php");
        $modelNamespace = "App\\Models\\{$this->domainNamespace}";

        $v = $this->dnSnake;
        $rn = $this->dnPSnake;

        $stub = <<<PHP
<?php

use {$modelNamespace};

it('can create a {$v}', function () {
    \${$v} = {$this->dn}::factory()->create();

    expect(\${$v})->toBeInstanceOf({$this->dn}::class);
    expect(\${$v}->id)->not->toBeNull();
});

it('can update a {$v}', function () {
    \${$v} = {$this->dn}::factory()->create();

    // TODO: update and assert changed field
    expect(\${$v})->toBeInstanceOf({$this->dn}::class);
});

it('can delete a {$v}', function () {
    \${$v} = {$this->dn}::factory()->create();
    \$id = \${$v}->id;

    \${$v}->delete();

    expect({$this->dn}::find(\$id))->toBeNull();
});
PHP;

        $this->putFile($path, $stub);
        $this->step("  ✓ Test: <info>tests/Feature/{$this->domainPath}Test.php</info>");
    }

    /**
     * Register the resource in config/permission-resources.php:
     * the 'resources' abilities entry and a 'display_names.resources' label.
     *
     * Deliberately does not touch 'permission_groups' or 'role_permissions' —
     * an ungrouped resource falls back to the 'other' group, and granting no
     * role automatically is the safer default; the operator assigns both.
     */
    private function registerPermissions(): void
    {
        $path = config_path('permission-resources.php');

        if (! $this->fileExists($path)) {
            $this->warn('  ⏭  config/permission-resources.php not found');

            return;
        }

        $content = $this->readFile($path);

        if (str_contains($content, "'{$this->dnPSnake}' =>")) {
            $this->skipFile($path, "'{$this->dnPSnake}' already registered in permission-resources.php");

            if ($this->withExport) {
                $this->warnAboutMissingExportAbility($path);
            }

            return;
        }

        $label = Str::headline($this->dnPSnake);

        // Insert into the 2nd occurrence of "'resources' => [" (display_names.resources)
        // before the 1st (top-level resources), so the earlier offset stays valid.
        $content = $this->insertAfterNthOccurrence(
            $content,
            "'resources' => [",
            "            '{$this->dnPSnake}' => ['en' => '{$label}', 'tr' => '{$label}'], // TODO: translate to Turkish\n",
            2,
        );

        $content = $this->insertAfterNthOccurrence(
            $content,
            "'resources' => [",
            "        '{$this->dnPSnake}' => null, // all abilities\n",
            1,
        );

        $this->writeFile($path, $content);
        $this->step("  ✓ Permissions: <info>config/permission-resources.php</info> ('{$this->dnPSnake}' registered, not yet assigned to a role)");
    }

    /**
     * An existing entry is the operator's own, so it is not edited: say what to add
     * when the ability list it carries would leave `{resource}.export` unseeded.
     */
    private function warnAboutMissingExportAbility(string $path): void
    {
        $resources = (require $path)['resources'] ?? [];
        $registered = array_key_exists($this->dnPSnake, $resources);
        $abilities = $resources[$this->dnPSnake] ?? null;

        // Like PermissionEnum::allFor(): null and an empty list both mean every ability.
        if ($registered && (! $abilities || in_array('export', $abilities, true))) {
            return;
        }

        $this->warn($registered
            ? "  ⚠  '{$this->dnPSnake}' has no 'export' ability. Add 'export' to its list under 'resources' in config/permission-resources.php, then run: php artisan sk:seed-permissions"
            : "  ⚠  '{$this->dnPSnake}' is not listed under 'resources' in config/permission-resources.php. Add '{$this->dnPSnake}' => null there, then run: php artisan sk:seed-permissions");
    }

    /**
     * Insert $insert right after the line containing the Nth occurrence of $needle.
     * No-op (returns $content unchanged) if fewer than $occurrence matches exist.
     */
    private function insertAfterNthOccurrence(string $content, string $needle, string $insert, int $occurrence): string
    {
        $pos = -1;

        for ($i = 0; $i < $occurrence; $i++) {
            $pos = strpos($content, $needle, $pos + 1);

            if ($pos === false) {
                return $content;
            }
        }

        $lineEnd = strpos($content, "\n", $pos) + 1;

        return substr($content, 0, $lineEnd).$insert.substr($content, $lineEnd);
    }

    /**
     * Give every belongsTo relation its column as a field: without it the
     * generated forms and requests cannot save a record.
     */
    private function addForeignKeyFields(): void
    {
        foreach ($this->relations as $relation) {
            if ($relation['type'] !== 'belongsTo') {
                continue;
            }

            $column = "{$relation['name']}_id";
            $index = array_search($column, array_column($this->fields, 'name'), true);

            // An existing table is not changed, so a column it lacks must not be written to.
            if ($index === false && $this->fromMigration) {
                continue;
            }

            $this->fields[$index === false ? count($this->fields) : $index] = [
                'name' => $column,
                'type' => $this->foreignKeyMethodOf($column, $relation['related']) === 'foreignId' ? 'unsignedBigInteger' : 'string',
                'nullable' => $index !== false && ($this->fields[$index]['nullable'] ?? false),
            ];
            $this->foreignKeys[$column] = $relation['related'];
        }
    }

    /**
     * Class of a related model. A nested model lives in App\Models\{Sub}, but can
     * point at a top-level one. A name with a path is always the full one.
     */
    private function relatedClass(string $related): string
    {
        return str_contains($related, '\\') || class_exists("App\\Models\\{$related}") ? "App\\Models\\{$related}" : "{$this->modelNamespace()}\\{$related}";
    }

    /** Table of a related model; one that does not exist yet gets Laravel's default name. */
    private function relatedTable(string $related): string
    {
        $class = $this->relatedClass($related);

        return match (true) {
            is_subclass_of($class, Model::class) => (new $class)->getTable(),
            // The name this command gives the table of a nested domain.
            str_contains($related, '\\') => $this->relatedResource($related),
            default => Str::snake(Str::pluralStudly($related)),
        };
    }

    /** Primary key of a related model; one that does not exist yet gets `id`. */
    private function relatedKey(string $related): string
    {
        $class = $this->relatedClass($related);

        return is_subclass_of($class, Model::class) ? (new $class)->getKeyName() : 'id';
    }

    /** Resource name of a related model, as its own module has it: the table may be called otherwise. */
    private function relatedResource(string $related): string
    {
        $segments = explode('\\', Str::after($this->relatedClass($related), 'App\\Models\\'));

        return Str::plural(implode('_', array_map(Str::snake(...), $segments)));
    }

    /**
     * What the form's select of each belongsTo relation reads its options from,
     * by resource: the controller method and its name. Empty without generated forms.
     *
     * The route is named {resource}.{related resource}.options, so it needs the
     * related resource's own `read` permission.
     *
     * @return array<string, array{action: string, method: string}>
     */
    private function relationOptions(): array
    {
        if (! $this->withAdmin || $this->vueMode !== 'full' || ! $this->withVueFields) {
            return [];
        }

        $options = [];

        foreach ($this->foreignKeys as $related) {
            $resource = $this->relatedResource($related);
            $key = $this->relatedKey($related);
            $value = $key === 'id' ? '' : "\n            value: '{$key}',";
            $class = '\\'.$this->relatedClass($related);
            $action = Str::camel(class_basename($related)).'Options';
            $note = 'Narrow the query if some records must stay hidden.';

            if ($related === 'User') {
                $note = 'Lists the users the Users table shows.';
                $query = "\\App\\Domain\\User\\Queries\\UserDatatableQuery::applyVisibilityScope({$class}::query(), request()->user())->orderBy('first_name')";
                [$search, $label] = ["'first_name', 'last_name', 'email'", 'full_name'];
            } else {
                $label = $this->labelColumn($related);
                $translatable = $this->isTranslatable($related, $label);
                $query = "{$class}::query()->orderBy('".($translatable ? $key : $label)."')";
                $search = $translatable ? $this->translatableSearch($label) : "'{$label}'";
                $note .= $label === $key ? "\n     * TODO: no name column was found; set `search` and `label`, or the select shows ids." : '';
            }

            $options[$resource] = ['action' => $action, 'method' => <<<METHOD

    /**
     * Options of the {$this->attributeLabel(Str::snake(class_basename($related)).'_id')} select. Gated by {$resource}.read.
     * {$note}
     */
    public function {$action}(): ApiResponse
    {
        return to_api(RemoteOptions::from(
            {$query},
            search: [{$search}],
            label: '{$label}',{$value}
        ));
    }

METHOD];
        }

        return $options;
    }

    /** The column that names a record of the related model; its key when there is none. */
    private function labelColumn(string $related): string
    {
        try {
            $types = array_column(Schema::getColumns($this->relatedTable($related)), 'type_name', 'name');
        } catch (Throwable) {
            $types = [];
        }

        foreach (self::LABEL_COLUMNS as $column) {
            // A json column is only text when the model translates it.
            if (isset($types[$column]) && ($this->isTranslatable($related, $column) || ! in_array(strtolower($types[$column]), ['json', 'jsonb'], true))) {
                return $column;
            }
        }

        return $this->relatedKey($related);
    }

    /** Asks the model: SQLite and MariaDB report a json column as text. */
    private function isTranslatable(string $related, string $column): bool
    {
        $class = $this->relatedClass($related);

        return method_exists($class, 'isTranslatableAttribute') && (new $class)->isTranslatableAttribute($column);
    }

    /**
     * Apply relation methods to the generated model and (for belongsTo) add FK
     * columns to the migration file.
     */
    private function applyRelations(): void
    {
        $this->applyRelationsToModel();
        $this->applyRelationsToMigration();
    }

    private function applyRelationsToModel(): void
    {
        $modelPath = $this->modelPath();

        if (! $this->fileExists($modelPath)) {
            $this->warn('  ⏭  Model file not found — cannot inject relations.');

            return;
        }

        $content = $this->readFile($modelPath);
        $methods = [];
        $imports = [];

        foreach ($this->relations as $rel) {
            // The model of an earlier run, or one the operator wrote.
            if (preg_match("/function\s+{$rel['name']}\s*\(/i", $content) === 1) {
                continue;
            }

            [$method, $import] = $this->buildRelationMethod($rel);
            $methods[] = $method;
            $imports[] = $import;
        }

        if ($methods === []) {
            return;
        }

        // Add missing use imports before the class declaration
        foreach (array_unique(array_filter($imports)) as $import) {
            if (! str_contains($content, $import)) {
                $content = preg_replace(
                    '/(use Illuminate\\\\Database\\\\Eloquent\\\\Model;)/',
                    "use Illuminate\\Database\\Eloquent\\Model;\n{$import}",
                    $content,
                    1
                ) ?? $content;
            }
        }

        // Append relation methods before the final closing brace
        $methodsBlock = "\n".implode("\n\n", $methods)."\n";
        $content = preg_replace('/\}\s*$/', $methodsBlock."}\n", $content) ?? $content;

        $this->writeFile($modelPath, $content);
        $this->step('  ✓ Relations injected into: <info>app/Models/'.str_replace(app_path('Models/').'/', '', $modelPath).'</info>');
    }

    /**
     * Build a single Eloquent relation method and its required import.
     *
     * @param  array{type: string, related: string, name: string}  $rel
     * @return array{string, string} [methodCode, importStatement]
     */
    private function buildRelationMethod(array $rel): array
    {
        $type = $rel['type'];
        $related = $rel['related'];
        $class = $this->relatedClass($related);

        // In a nested model a bare `User::class` would mean App\Models\{Sub}\User.
        if ($class !== "{$this->modelNamespace()}\\{$related}") {
            $related = "\\{$class}";
        }

        $name = $rel['name'];
        // Eloquent would derive the column from the related key's name.
        $foreignKey = $type === 'belongsTo' && $this->relatedKey($rel['related']) !== 'id' ? ", '{$name}_id'" : '';

        return match ($type) {
            'belongsTo' => [
                <<<PHP
    public function {$name}(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo
    {
        return \$this->belongsTo({$related}::class{$foreignKey});
    }
PHP,
                'use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;',
            ],
            'hasMany' => [
                <<<PHP
    public function {$name}(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany
    {
        return \$this->hasMany({$related}::class);
    }
PHP,
                'use Illuminate\\Database\\Eloquent\\Relations\\HasMany;',
            ],
            'morphTo' => [
                <<<PHP
    public function {$name}(): \\Illuminate\\Database\\Eloquent\\Relations\\MorphTo
    {
        return \$this->morphTo();
    }
PHP,
                'use Illuminate\\Database\\Eloquent\\Relations\\MorphTo;',
            ],
            default => ['', ''],
        };
    }

    /**
     * Add FK columns and morph columns to the generated migration file.
     * Only belongsTo adds a foreign key column. hasMany does not (FK is on the other side).
     * morphTo adds a nullable {name}_type and {name}_id pair: the target is a class name, so the
     * forms do not ask for it and the application sets it.
     */
    private function applyRelationsToMigration(): void
    {
        if ($this->fromMigration) {
            return; // migration was pre-existing — do not touch it
        }

        $migPath = $this->findMigration();

        if ($migPath === null) {
            return;
        }

        $content = $this->readFile($migPath);
        $extra = '';

        foreach ($this->relations as $rel) {
            if ($rel['type'] === 'belongsTo') {
                $fkColumn = $rel['name'].'_id';
                $table = $this->relatedTable($rel['related']);
                $key = $this->relatedKey($rel['related']);
                $table = match (true) {
                    $key !== 'id' => "'{$table}', '{$key}'",
                    $table === Str::plural($rel['name']) => '',
                    default => "'{$table}'",
                };
                $line = "            \$table->{$this->foreignKeyMethod($rel['related'])}('{$fkColumn}')->constrained({$table})->cascadeOnDelete();";

                if (! str_contains($content, $line)) {
                    $extra .= "{$line}\n";
                }
            } elseif ($rel['type'] === 'morphTo') {
                $morphName = $rel['name'];
                // Text holds the integer, UUID or ULID key of any model; nullableMorphs() only holds one kind.
                $line = "            \$table->string('{$morphName}_type')->nullable();\n"
                    ."            \$table->string('{$morphName}_id', 36)->nullable();\n"
                    ."            \$table->index(['{$morphName}_type', '{$morphName}_id']);";

                if (! str_contains($content, $line)) {
                    $extra .= "{$line}\n";
                }
            }
            // hasMany: FK is on the related model's table — no column here
        }

        if ($extra === '') {
            return;
        }

        // Insert before $table->timestamps();
        $content = preg_replace(
            '/(\s+\$table->timestamps\(\);)/',
            "\n{$extra}$1",
            $content,
            1
        ) ?? $content;

        $this->writeFile($migPath, $content);
        $this->step('  ✓ Migration updated with relation columns.');
    }

    /** Like foreignKeyMethod(), but an existing column knows better than a model that may not exist yet. */
    private function foreignKeyMethodOf(string $column, string $related): string
    {
        $imported = $this->importedKeyMethods[$column] ?? null;

        if ($imported !== null && $imported !== 'string') {
            return $imported;
        }

        $method = $this->foreignKeyMethod($related);

        // A text column holds no integer key.
        return $imported === 'string' && $method === 'foreignId' ? 'foreignUuid' : $method;
    }

    /**
     * Blueprint method whose column type matches the related model's primary key.
     * A related model that does not exist yet keeps Laravel's bigint default.
     */
    private function foreignKeyMethod(string $related): string
    {
        $class = $this->relatedClass($related);

        if (! is_subclass_of($class, Model::class)) {
            return 'foreignId';
        }

        $traits = class_uses_recursive($class);

        return match (true) {
            isset($traits[HasUlids::class]) => 'foreignUlid',
            isset($traits[HasUuids::class]), (new $class)->getKeyType() === 'string' => 'foreignUuid',
            default => 'foreignId',
        };
    }

    /**
     * Return a Faker expression for a field.
     *
     * @param  array{name: string, type: string}  $field
     */
    private function fakeExpression(array $field): string
    {
        $name = $field['name'];
        $type = $field['type'];

        if ($type === 'translatable') {
            $text = in_array($name, ['name', 'title'], true) ? $this->fakeExpression(['name' => $name, 'type' => 'string']) : 'fake()->sentence()';

            return "[ContentLocales::default() => {$text}]";
        }

        // Named field heuristics
        if ($name === 'name') {
            return 'fake()->name()';
        }

        if ($name === 'email') {
            return 'fake()->unique()->safeEmail()';
        }

        if ($name === 'title') {
            return 'fake()->sentence()';
        }

        if ($name === 'description' || $name === 'body' || $name === 'content') {
            return 'fake()->paragraph()';
        }

        if ($name === 'phone' || $name === 'phone_number') {
            return 'fake()->phoneNumber()';
        }

        if (str_ends_with($name, '_url') || $name === 'url') {
            return 'fake()->url()';
        }

        if (str_ends_with($name, '_at')) {
            return 'fake()->dateTime()';
        }

        // Type-based fallback
        return match ($type) {
            'integer', 'bigInteger', 'unsignedBigInteger' => 'fake()->numberBetween(1, 1000)',
            'float', 'decimal' => 'fake()->randomFloat(2, 0, 999)',
            'boolean' => 'fake()->boolean()',
            'text', 'longText' => 'fake()->paragraphs(2, true)',
            'json' => "'[]'",
            'date' => 'fake()->date()',
            'dateTime', 'timestamp' => 'fake()->dateTime()',
            default => 'fake()->word()',
        };
    }
}
