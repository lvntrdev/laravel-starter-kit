<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\MakeDomainCommand;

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
        $this->line("  ✓ Policy: <info>app/Policies/{$this->dn}Policy.php</info>");
    }

    private function createFactory(): void
    {
        $path = database_path("factories/{$this->domainPath}Factory.php");
        // Mirrors the model's sub-namespace: Laravel resolves the factory of
        // App\Models\School\Student as Database\Factories\School\StudentFactory.
        $factoryNamespace = rtrim('Database\\Factories\\'.$this->domainDirectoryNamespace(), '\\');
        $modelNamespace = "App\\Models\\{$this->domainNamespace}";

        $fakeFields = collect($this->fields)
            ->map(fn ($f) => "            '{$f['name']}' => {$this->fakeExpression($f)},")
            ->implode("\n");

        $stub = <<<PHP
<?php

namespace {$factoryNamespace};

use {$modelNamespace};
use Illuminate\Database\Eloquent\Factories\Factory;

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
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($path, $stub);
        $this->line("  ✓ Factory: <info>database/factories/{$this->domainPath}Factory.php</info>");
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
        $this->line("  ✓ Seeder: <info>database/seeders/{$this->dn}Seeder.php</info>");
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
        $this->line("  ✓ Test: <info>tests/Feature/{$this->domainPath}Test.php</info>");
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

        if (! file_exists($path)) {
            $this->warn('  ⏭  config/permission-resources.php not found');

            return;
        }

        $content = file_get_contents($path);

        if (str_contains($content, "'{$this->dnPSnake}' =>")) {
            $this->warn("  ⏭  '{$this->dnPSnake}' already registered in permission-resources.php");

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

        file_put_contents($path, $content);
        $this->line("  ✓ Permissions: <info>config/permission-resources.php</info> ('{$this->dnPSnake}' registered, not yet assigned to a role)");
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

        if (! file_exists($modelPath)) {
            $this->warn('  ⏭  Model file not found — cannot inject relations.');

            return;
        }

        $content = file_get_contents($modelPath);
        $methods = [];
        $imports = [];

        foreach ($this->relations as $rel) {
            [$method, $import] = $this->buildRelationMethod($rel);
            $methods[] = $method;
            $imports[] = $import;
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

        file_put_contents($modelPath, $content);
        $this->line('  ✓ Relations injected into: <info>app/Models/'.str_replace(app_path('Models/').'/', '', $modelPath).'</info>');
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

        // A nested model lives in App\Models\{Sub}; a bare `User::class` there
        // would mean App\Models\{Sub}\User.
        if ($this->domainDirectoryNamespace() !== '' && class_exists("App\\Models\\{$related}")) {
            $related = "\\App\\Models\\{$related}";
        }

        $name = $rel['name'];

        return match ($type) {
            'belongsTo' => [
                <<<PHP
    public function {$name}(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo
    {
        return \$this->belongsTo({$related}::class);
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
     * morphTo adds a morphs() column pair.
     */
    private function applyRelationsToMigration(): void
    {
        if ($this->fromMigration) {
            return; // migration was pre-existing — do not touch it
        }

        $pattern = database_path('migrations/*_create_'.$this->dnPSnake.'_table.php');
        $files = glob($pattern);

        if (empty($files)) {
            return;
        }

        $migPath = end($files);
        $content = file_get_contents($migPath);
        $extra = '';

        foreach ($this->relations as $rel) {
            if ($rel['type'] === 'belongsTo') {
                $fkColumn = Str::snake($rel['related']).'_id';
                $line = "            \$table->{$this->foreignKeyMethod($rel['related'])}('{$fkColumn}')->constrained()->cascadeOnDelete();";

                if (! str_contains($content, $line)) {
                    $extra .= "{$line}\n";
                }
            } elseif ($rel['type'] === 'morphTo') {
                $morphName = $rel['name'];
                $line = "            \$table->morphs('{$morphName}');";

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

        file_put_contents($migPath, $content);
        $this->line('  ✓ Migration updated with relation columns.');
    }

    /**
     * Blueprint method whose column type matches the related model's primary key.
     * A related model that does not exist yet keeps Laravel's bigint default.
     */
    private function foreignKeyMethod(string $related): string
    {
        $class = "App\\Models\\{$related}";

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
            'json' => '[]',
            'date' => 'fake()->date()',
            'dateTime', 'timestamp' => 'fake()->dateTime()',
            default => 'fake()->word()',
        };
    }
}
