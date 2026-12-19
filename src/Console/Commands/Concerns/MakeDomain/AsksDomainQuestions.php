<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\MakeDomainCommand;

/**
 * The interactive wizard and its option parsing: name, fields, layers, relations, Vue mode.
 *
 * Part of {@see MakeDomainCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait AsksDomainQuestions
{
    /**
     * Step 1: Ask for the domain (model) name.
     */
    private function askDomainName(): bool
    {
        $raw = $this->argument('name');

        if (! $raw) {
            $raw = $this->ask('📦 Domain (Model) name? (e.g.: Student, Product, Category)');
        }

        if (! $raw) {
            $this->error('Domain name is required.');

            return false;
        }

        if (! $this->isValidDomainName($raw)) {
            $this->error('Invalid domain name. Use only letters, numbers, hyphens and underscores in segments.');

            return false;
        }

        $this->domainSegments = collect(preg_split('/[\/\\\\]+/', $raw) ?: [])
            ->filter()
            ->map(fn (string $segment): string => Str::studly($segment))
            ->values()
            ->all();

        $this->domainPath = implode('/', $this->domainSegments);
        $this->domainNamespace = implode('\\', $this->domainSegments);
        $this->dn = (string) last($this->domainSegments);
        $this->dnPlural = Str::plural($this->dn);
        $this->dnSnake = collect($this->domainSegments)->map(fn (string $segment): string => Str::snake($segment))->implode('_');
        $this->dnPSnake = Str::plural($this->dnSnake);

        return true;
    }

    /**
     * Step 2: Ask for fields interactively or parse from --fields option.
     */
    private function askFields(): void
    {
        $raw = $this->option('fields');

        // If --fields option was given, parse it directly
        if ($raw) {
            $this->fields = collect(explode(',', $raw))
                ->map(function (string $f) {
                    $parts = explode(':', trim($f));

                    return ['name' => trim($parts[0]), 'type' => trim($parts[1] ?? 'string')];
                })
                ->all();

            return;
        }

        $this->newLine();
        $this->info('📝 Field definition — leave empty to finish');
        $this->line('   Available types: '.implode(', ', self::FIELD_TYPES));
        $this->newLine();

        $index = 1;

        while (true) {
            $fieldName = $this->ask("   Field {$index} — name (empty = finish)");

            if (! $fieldName || trim($fieldName) === '') {
                break;
            }

            $fieldName = Str::snake(trim($fieldName));

            $fieldType = $this->choice(
                "   Field {$index} — \"{$fieldName}\" type",
                self::FIELD_TYPES,
                0 // default: string
            );

            $this->fields[] = ['name' => $fieldName, 'type' => $fieldType];
            $index++;
        }

        if (empty($this->fields)) {
            $this->fields = [['name' => 'name', 'type' => 'string']];
            $this->warn('   Default field added: name:string');
        }

        $this->newLine();
        $this->table(
            ['#', 'Field Name', 'Type'],
            collect($this->fields)->map(fn ($f, $i) => [$i + 1, $f['name'], $f['type']])->all()
        );
    }

    /**
     * Parse fields, ID type, and soft deletes from an existing migration file.
     */
    private function parseFieldsFromMigration(string $filename): bool
    {
        $path = database_path('migrations/'.$filename);

        if (! file_exists($path)) {
            // Try glob match (partial filename)
            $matches = glob(database_path('migrations/*'.$filename.'*'));

            if (empty($matches)) {
                $this->error("Migration file not found: {$filename}");

                return false;
            }

            $path = end($matches);
        }

        $content = file_get_contents($path);

        $this->info('📄 Parsing migration: '.basename($path));

        // Detect ID type
        if (preg_match('/\$table->uuid\s*\(\s*[\'"]id[\'"]\s*\)/', $content)) {
            $this->idType = 'uuid';
        } elseif (preg_match('/\$table->ulid\s*\(\s*[\'"]id[\'"]\s*\)/', $content)) {
            $this->idType = 'ulid';
        } else {
            $this->idType = 'id';
        }

        // Detect soft deletes
        if (preg_match('/\$table->softDeletes\s*\(/', $content)) {
            $this->withSoftDeletes = true;
        }

        // Extract columns — skip system columns
        $skipColumns = ['id', 'created_at', 'updated_at', 'deleted_at'];

        // Match patterns like: $table->string('name'), $table->integer('age')->nullable(), etc.
        preg_match_all(
            '/\$table->(\w+)\s*\(\s*[\'"](\w+)[\'"]/',
            $content,
            $matches,
            PREG_SET_ORDER,
        );

        // Also skip non-column methods
        $skipMethods = [
            'id', 'uuid', 'ulid', 'timestamps', 'softDeletes',
            'primary', 'unique', 'index', 'foreign', 'dropColumn',
            'dropForeign', 'dropIndex', 'dropUnique', 'dropPrimary',
            'rememberToken', 'morphs', 'nullableMorphs',
        ];

        foreach ($matches as $match) {
            $method = $match[1];
            $column = $match[2];

            if (in_array($column, $skipColumns) || in_array($method, $skipMethods)) {
                continue;
            }

            // Map Blueprint method to field type
            $type = $this->blueprintMethodToFieldType($method);

            if ($type !== null) {
                $this->fields[] = ['name' => $column, 'type' => $type];
            }
        }

        // Handle foreignId separately — detect $table->foreignId('xxx')
        preg_match_all(
            '/\$table->foreignId\s*\(\s*[\'"](\w+)[\'"]/',
            $content,
            $foreignMatches,
        );

        foreach ($foreignMatches[1] ?? [] as $foreignColumn) {
            if (! collect($this->fields)->contains('name', $foreignColumn)) {
                $this->fields[] = ['name' => $foreignColumn, 'type' => 'unsignedBigInteger'];
            }
        }

        if (empty($this->fields)) {
            $this->warn('  No fields found in migration.');
            $this->fields = [['name' => 'name', 'type' => 'string']];
        }

        $this->newLine();
        $this->components->twoColumnDetail('ID Type', $this->idType);
        $this->components->twoColumnDetail('Soft Deletes', $this->withSoftDeletes ? 'Yes' : 'No');
        $this->newLine();
        $this->table(
            ['#', 'Field Name', 'Type'],
            collect($this->fields)->map(fn ($f, $i) => [$i + 1, $f['name'], $f['type']])->all()
        );

        return true;
    }

    /**
     * Parse fields, ID type, and soft deletes from an existing database table.
     */
    private function parseFieldsFromTable(string $table): bool
    {
        if (! Schema::hasTable($table)) {
            $this->error("Table not found: {$table}");

            return false;
        }

        $columns = Schema::getColumns($table);

        // The generated model, datatable and resource assume an `id` key plus Eloquent timestamps.
        $missing = array_values(array_diff(['id', 'created_at', 'updated_at'], array_column($columns, 'name')));

        if ($missing !== []) {
            $this->error("Table {$table} is missing required column(s): ".implode(', ', $missing).'. --from-table needs an `id` key and created_at/updated_at timestamps.');

            return false;
        }

        $this->info("🗄  Reading table: {$table}");
        $this->tableName = $table;

        foreach ($columns as $column) {
            $name = $column['name'];
            $type = $this->dbTypeToFieldType($column['type'], $column['type_name']);

            if ($name === 'id') {
                // Integer key → auto-increment; 26-char string → ULID; any other string key → UUID
                $this->idType = match (true) {
                    in_array($type, ['integer', 'bigInteger', 'unsignedBigInteger'], true) => 'id',
                    str_contains(strtolower($column['type']), '(26)') => 'ulid',
                    default => 'uuid',
                };

                continue;
            }

            if ($name === 'deleted_at') {
                $this->withSoftDeletes = true;

                continue;
            }

            if (in_array($name, ['created_at', 'updated_at'], true) || ($column['generation'] ?? null) !== null) {
                continue;
            }

            $this->fields[] = ['name' => $name, 'type' => $type];
        }

        if (empty($this->fields)) {
            $this->error("No fillable columns found in table: {$table}");

            return false;
        }

        $this->newLine();
        $this->components->twoColumnDetail('ID Type', $this->idType);
        $this->components->twoColumnDetail('Soft Deletes', $this->withSoftDeletes ? 'Yes' : 'No');
        $this->newLine();
        $this->table(
            ['#', 'Field Name', 'Type'],
            collect($this->fields)->map(fn ($f, $i) => [$i + 1, $f['name'], $f['type']])->all()
        );

        return true;
    }

    /**
     * Map a database column type (full `type` first, then `type_name`) to a field type string.
     */
    private function dbTypeToFieldType(string $type, string $typeName): string
    {
        $type = strtolower($type);
        $fieldType = self::DB_TYPE_TO_FIELD_TYPE[$type] ?? self::DB_TYPE_TO_FIELD_TYPE[strtolower($typeName)] ?? 'string';

        return $fieldType === 'bigInteger' && str_contains($type, 'unsigned') ? 'unsignedBigInteger' : $fieldType;
    }

    /**
     * Map a Blueprint column method to a field type string.
     *
     * @return string|null null if the method is not a recognized column type
     */
    private function blueprintMethodToFieldType(string $method): ?string
    {
        return match ($method) {
            'string', 'char' => 'string',
            'integer', 'tinyInteger', 'smallInteger', 'mediumInteger' => 'integer',
            'bigInteger' => 'bigInteger',
            'unsignedInteger', 'unsignedTinyInteger', 'unsignedSmallInteger', 'unsignedMediumInteger' => 'integer',
            'unsignedBigInteger' => 'unsignedBigInteger',
            'float' => 'float',
            'double' => 'float',
            'decimal', 'unsignedDecimal' => 'decimal',
            'boolean' => 'boolean',
            'text', 'mediumText' => 'text',
            'longText' => 'longText',
            'json', 'jsonb' => 'json',
            'date' => 'date',
            'dateTime', 'dateTimeTz' => 'dateTime',
            'timestamp', 'timestampTz' => 'timestamp',
            'enum' => 'string',
            'year' => 'integer',
            'binary' => 'text',
            default => null,
        };
    }

    /**
     * Step 3: Ask the ID type for the model and migration.
     */
    private function askIdType(): void
    {
        $opt = $this->option('id-type');

        if ($opt && in_array($opt, ['id', 'uuid', 'ulid'])) {
            $this->idType = $opt;

            return;
        }

        $this->newLine();
        $this->info('🔑 ID type selection');

        $choices = [
            'uuid — UUID v4 string',
            'ulid — ULID string',
            'id — auto-increment bigint',
        ];

        $selected = $this->choice('   Model ID type?', $choices, 0);

        $this->idType = match (true) {
            str_starts_with($selected, 'uuid') => 'uuid',
            str_starts_with($selected, 'ulid') => 'ulid',
            default => 'id',
        };
    }

    /**
     * Step 4: Ask which layers to generate.
     */
    private function askLayers(): void
    {
        $this->newLine();
        $this->info('⚙️  Layer selection');

        $this->withAdmin = $this->resolveFlag('admin', '   Create Admin layer (Controller + Routes)?');
        $this->withApi = $this->resolveFlag('api', '   Create API layer (Controller + Routes)?');
        $this->withEvents = $this->resolveFlag('events', '   Create Event and Listener layer?');

        // Skip soft-deletes prompt when parsed from migration
        if (! $this->fromMigration) {
            $this->withSoftDeletes = $this->resolveFlag('soft-deletes', '   Add soft delete support?');
        }

        $this->askVueMode();
    }

    /**
     * Step 4: Show configuration summary and ask for confirmation.
     */
    private function showSummaryAndConfirm(): bool
    {
        $this->newLine();
        $this->info('┌─────────────────────────────────────┐');
        $this->info('│      📋 Configuration Summary      │');
        $this->info('└─────────────────────────────────────┘');

        $this->newLine();

        $optInExtras = collect([
            $this->withPolicy ? 'policy' : null,
            $this->withFactory ? 'factory' : null,
            $this->withSeeder ? 'seeder' : null,
            $this->withTest ? 'test' : null,
            $this->withPermissions ? 'permissions' : null,
        ])->filter()->implode(', ');

        $relationsDisplay = $this->relations !== []
            ? collect($this->relations)->map(fn ($r) => "{$r['type']}:{$r['related']}")->implode(', ')
            : 'none';

        $this->table(['Setting', 'Value'], [
            ['Domain', $this->domainPath],
            ['Plural', $this->dnPlural],
            ['ID Type', $this->idType],
            ['Fields', collect($this->fields)->map(fn ($f) => "{$f['name']}:{$f['type']}")->implode(', ')],
            ['Admin Layer', $this->withAdmin ? '✅ Yes' : '❌ No'],
            ['API Layer', $this->withApi ? '✅ Yes' : '❌ No'],
            ['Event/Listener', $this->withEvents ? '✅ Yes' : '❌ No'],
            ['Soft Deletes', $this->withSoftDeletes ? '✅ Yes' : '❌ No'],
            ['Vue Pages', $this->vueMode === 'none' ? '❌ No' : '✅ '.ucfirst($this->vueMode)],
            ...($this->vueMode === 'full' ? [['Vue Fields', $this->withVueFields ? '✅ Yes' : '❌ No']] : []),
            ['Opt-in extras', $optInExtras !== '' ? "✅ {$optInExtras}" : '❌ none'],
            ['Relations', $relationsDisplay],
        ]);

        if (! $this->confirm('Proceed with this configuration?', true)) {
            $this->warn('Cancelled.');

            return false;
        }

        return true;
    }

    /**
     * Check --flag / --no-flag options; if neither is set, prompt interactively.
     */
    private function resolveFlag(string $flag, string $question): bool
    {
        if ($this->option($flag)) {
            return true;
        }

        if ($this->option("no-{$flag}")) {
            return false;
        }

        return $this->confirm($question, true);
    }

    /**
     * Resolve opt-in flags from --with-* options and --with= shorthand.
     * Called after askLayers(). Default for every flag is false — no prompt.
     */
    private function resolveOptInFlags(): void
    {
        // --with=policy,factory,test,seeder,relations shorthand
        $withShorthand = $this->option('with');

        if ($withShorthand) {
            $parts = array_map('trim', explode(',', (string) $withShorthand));

            foreach ($parts as $part) {
                match ($part) {
                    'policy' => $this->withPolicy = true,
                    'factory' => $this->withFactory = true,
                    'seeder' => $this->withSeeder = true,
                    'test' => $this->withTest = true,
                    'permissions' => $this->withPermissions = true,
                    'relations' => $this->withRelations = true,
                    default => null,
                };
            }
        }

        // Individual --with-* flags override shorthand (additive)
        if ($this->option('with-policy')) {
            $this->withPolicy = true;
        }

        if ($this->option('with-factory')) {
            $this->withFactory = true;
        }

        if ($this->option('with-seeder')) {
            $this->withSeeder = true;
        }

        if ($this->option('with-test')) {
            $this->withTest = true;
        }

        if ($this->option('with-permissions')) {
            $this->withPermissions = true;
        }

        // --relations= (non-interactive) implies --with-relations
        if ($this->option('relations') || $this->option('with-relations')) {
            $this->withRelations = true;
        }
    }

    /**
     * Parse or interactively collect relation definitions.
     *
     * Supported types: belongsTo, hasMany, morphTo
     * --relations="belongsTo:User,hasMany:Comment,morphTo:commentable"
     */
    private function askRelations(): void
    {
        $raw = $this->option('relations');

        if ($raw) {
            $this->relations = $this->parseRelationsString((string) $raw);

            return;
        }

        $this->newLine();
        $this->info('🔗 Relation definition — leave empty to finish');
        $this->line('   Supported types: belongsTo, hasMany, morphTo');
        $this->line('   Example: belongsTo User  →  adds belongsTo relation + foreignId migration column');
        $this->newLine();

        $index = 1;
        $seenRelated = [];

        while (true) {
            $type = $this->choice(
                "   Relation {$index} — type (empty = done)",
                ['done', 'belongsTo', 'hasMany', 'morphTo'],
                0
            );

            if ($type === 'done') {
                break;
            }

            if ($type === 'morphTo') {
                // morphTo has no explicit "related" model — ask for method name
                $name = $this->ask("   Relation {$index} — morph method name (e.g. commentable)", 'morphable');
                $name = Str::snake(trim((string) $name));

                $this->relations[] = [
                    'type' => 'morphTo',
                    'related' => '',
                    'name' => $name,
                ];
            } else {
                $related = $this->ask("   Relation {$index} — related Model name (StudlyCase, e.g. User)");

                if (! $related || trim($related) === '') {
                    $this->warn('   Skipped: related model name is required.');

                    continue;
                }

                $related = Str::studly(trim($related));

                // Circular dependency guard: A → B → A
                if ($related === $this->dn) {
                    $this->error("   Skipped: circular self-reference ({$this->dn} → {$this->dn}) is not supported.");

                    continue;
                }

                $name = Str::snake($related);

                if ($type === 'hasMany') {
                    $name = Str::plural($name);
                }

                // Duplicate guard
                $key = "{$type}:{$related}";

                if (in_array($key, $seenRelated, true)) {
                    $this->warn("   Skipped: duplicate relation {$type} {$related}.");

                    continue;
                }

                $seenRelated[] = $key;

                $this->relations[] = [
                    'type' => $type,
                    'related' => $related,
                    'name' => $name,
                ];
            }

            $index++;
        }

        if ($this->relations !== []) {
            $this->newLine();
            $this->table(
                ['#', 'Type', 'Related', 'Method'],
                collect($this->relations)->map(fn ($r, $i) => [$i + 1, $r['type'], $r['related'] ?: '(morph)', $r['name']])->all()
            );
        }
    }

    /**
     * Parse --relations="belongsTo:User,hasMany:Comment,morphTo:commentable"
     *
     * @return list<array{type: string, related: string, name: string}>
     */
    private function parseRelationsString(string $raw): array
    {
        $relations = [];
        $seenRelated = [];

        foreach (explode(',', $raw) as $entry) {
            $parts = explode(':', trim($entry), 2);

            if (count($parts) < 2) {
                $this->warn("  ⚠  Skipped invalid relation '{$entry}' — expected type:Related format.");

                continue;
            }

            $type = strtolower(trim($parts[0]));
            $related = trim($parts[1]);

            if (! in_array($type, ['belongsto', 'hasmany', 'morphto'], true)) {
                $this->warn("  ⚠  Skipped unknown relation type '{$type}' in '{$entry}'.");

                continue;
            }

            // Normalize type casing
            $type = match ($type) {
                'belongsto' => 'belongsTo',
                'hasmany' => 'hasMany',
                'morphto' => 'morphTo',
                default => $type,
            };

            if ($type === 'morphTo') {
                $name = Str::snake($related);
                $relations[] = ['type' => 'morphTo', 'related' => '', 'name' => $name];

                continue;
            }

            $related = Str::studly($related);

            if ($related === $this->dn) {
                $this->warn("  ⚠  Skipped circular self-reference: {$this->dn} → {$this->dn}.");

                continue;
            }

            $key = "{$type}:{$related}";

            if (in_array($key, $seenRelated, true)) {
                $this->warn("  ⚠  Skipped duplicate relation: {$type} {$related}.");

                continue;
            }

            $seenRelated[] = $key;

            $name = Str::snake($related);

            if ($type === 'hasMany') {
                $name = Str::plural($name);
            }

            $relations[] = ['type' => $type, 'related' => $related, 'name' => $name];
        }

        return $relations;
    }

    /**
     * Ask which Vue page mode to use.
     */
    private function askVueMode(): void
    {
        if (! $this->withAdmin) {
            $this->vueMode = 'none';

            return;
        }

        $opt = $this->option('vue');

        if ($opt && in_array($opt, ['none', 'empty', 'full'])) {
            $this->vueMode = $opt;

            if ($this->vueMode === 'full') {
                $this->askVueFields();
            }

            return;
        }

        $choices = [
            'full — Index (DataTable), Create, Edit, Form (FormBuilder)',
            'empty — Empty Index page only',
            'none — Skip Vue page generation',
        ];

        $selected = $this->choice('   Vue page generation?', $choices, 0);

        $this->vueMode = match (true) {
            str_starts_with($selected, 'full') => 'full',
            str_starts_with($selected, 'empty') => 'empty',
            default => 'none',
        };

        if ($this->vueMode === 'full') {
            $this->askVueFields();
        }
    }

    private function askVueFields(): void
    {
        if ($this->option('vue-fields')) {
            $this->withVueFields = true;

            return;
        }

        if ($this->option('no-vue-fields')) {
            $this->withVueFields = false;

            return;
        }

        if (empty($this->fields)) {
            return;
        }

        $this->withVueFields = $this->confirm('   Include model fields in DataTable & FormBuilder?', true);
    }
}
