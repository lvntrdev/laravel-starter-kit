<?php

namespace Lvntr\StarterKit\Console\Commands\Concerns\MakeDomain;

use Illuminate\Support\Str;
use Lvntr\StarterKit\Console\Commands\MakeDomainCommand;

/**
 * The HTTP side of the scaffold: form requests, controllers and routes.
 *
 * Part of {@see MakeDomainCommand}, split out by concern only: it reads and writes
 * that command's state and calls its other concerns.
 */
trait GeneratesHttpLayer
{
    private function createFormRequests(string $layer): void
    {
        $dir = $this->requestDirectory($layer);
        $storeImports = $this->buildFormRequestImports(false);
        $updateImports = $this->buildFormRequestImports(true);
        $rulesTrait = $this->fieldsOfType('translatable') !== [] ? "    use HasTranslatableRules;\n\n" : '';
        $required = $this->buildRequestRules('required', false);
        $updateMode = $layer === 'Api' ? 'sometimes' : 'required';
        $updateRules = $this->buildRequestRules($updateMode, true);
        $attrs = collect($this->fields)
            ->map(fn ($f) => match ($f['type']) {
                'translatable' => "            ...\$this->translatableAttributes(['{$f['name']}' => '{$this->attributeLabel($f['name'])}']),",
                'media' => "            '{$f['name']}' => '{$this->attributeLabel($f['name'])}',\n            '{$f['name']}.*' => '{$this->attributeLabel($f['name'])}',",
                default => "            '{$f['name']}' => '{$this->attributeLabel($f['name'])}',",
            })
            ->implode("\n");
        $namespace = $this->requestNamespace($layer);

        $this->putFile("{$dir}/Store{$this->dn}Request.php", <<<PHP
<?php

namespace {$namespace};

use Illuminate\Foundation\Http\FormRequest;{$storeImports}

class Store{$this->dn}Request extends FormRequest
{
{$rulesTrait}    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
{$required}
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
{$attrs}
        ];
    }
}
PHP);

        $this->putFile("{$dir}/Update{$this->dn}Request.php", <<<PHP
<?php

namespace {$namespace};

use Illuminate\Foundation\Http\FormRequest;{$updateImports}

class Update{$this->dn}Request extends FormRequest
{
{$rulesTrait}    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
{$updateRules}
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
{$attrs}
        ];
    }
}
PHP);

        $this->step("  ✓ {$layer} FormRequests: <info>Store, Update</info>");
    }

    private function createAdminController(): void
    {
        $path = $this->controllerPath('Admin');
        $v = $this->dnSnake;
        $rn = $this->dnPSnake;
        $namespace = $this->controllerNamespace('Admin');
        $actionsNamespace = $this->domainClassNamespace('Actions');
        $dtoNamespace = $this->domainClassNamespace('DTOs');
        $requestNamespace = $this->requestNamespace('Admin');
        $modelClass = $this->modelClass();
        $indexPage = $this->inertiaPagePath('Index');
        $createPage = $this->inertiaPagePath('Create');
        $showPage = $this->inertiaPagePath('Show');
        $editPage = $this->inertiaPagePath('Edit');

        $dtApiImport = '';
        $dtApiMethod = '';
        $exportImport = '';
        $resourceImport = '';
        $hasMedia = $this->fieldsOfType('media') !== [];
        $dataBody = $hasMedia
            ? 'return to_api(['.$this->recordWithMedia($v).']);'
            : "return to_api(\${$v});";
        $idProp = Str::camel($this->dn).'Id';
        $idCast = $this->idType === 'id' ? '(int)' : '(string)';

        // Full mode ships no Show page, so (like the kit's Users screen) it gets
        // no show() action either; see the matching route in appendAdminRoutes().
        $showMethod = $this->vueMode === 'full' ? '' : <<<METHOD

    public function show({$this->dn} \${$v}): Response
    {
        return Inertia::render('{$showPage}', [
            '{$v}' => \${$v},
        ]);
    }

METHOD;

        if ($this->vueMode === 'full') {
            $queriesNamespace = $this->domainClassNamespace('Queries');
            $resourceNs = $this->adminResourceNamespace();

            $dtApiImport = "\nuse {$queriesNamespace}\\{$this->dn}DatatableQuery;";
            $resourceImport = "\nuse {$resourceNs}\\{$this->dn}Resource;";

            $dtApiMethod = <<<METHOD

    public function dtApi({$this->dn}DatatableQuery \$query): ApiResponse
    {
        return \$query->response();
    }

METHOD;

            if ($this->withExport) {
                $exportImport = "\nuse Symfony\\Component\\HttpFoundation\\StreamedResponse;";
                $dtApiMethod .= <<<METHOD

    /** CSV download of the same rows as dtApi(). Gated by {$rn}.export. */
    public function export({$this->dn}DatatableQuery \$query): StreamedResponse
    {
        return \$query->export();
    }

METHOD;
            }

            $record = $hasMedia ? "\${$v}->load('media')" : "\${$v}";
            $dataBody = "return to_api(['{$v}' => new {$this->dn}Resource({$record})]);";
        }

        $optionMethods = implode('', array_column($this->relationOptions(), 'method'));

        if ($optionMethods !== '') {
            $dtApiMethod .= $optionMethods;
            $exportImport = "\nuse Lvntr\\StarterKit\\Http\\Responses\\RemoteOptions;"
                .(str_contains($optionMethods, 'ContentLocales') ? "\nuse Lvntr\\StarterKit\\Support\\ContentLocales;" : '')
                .$exportImport;
        }

        // An empty password is left out of the validated data, and the DTO needs the current one.
        $updateData = $this->hasField('password')
            ? "[...\$request->validated(), 'password' => \$request->validated('password') ?? \${$v}->password]"
            : '$request->validated()';

        $this->putFile($path, <<<PHP
<?php

namespace {$namespace};

use {$actionsNamespace}\\Create{$this->dn}Action;
use {$actionsNamespace}\\Delete{$this->dn}Action;
use {$actionsNamespace}\\Update{$this->dn}Action;
use {$dtoNamespace}\\{$this->dn}DTO;
use App\Http\Controllers\Controller;
use {$requestNamespace}\\Store{$this->dn}Request;
use {$requestNamespace}\\Update{$this->dn}Request;
use App\Http\Responses\ApiResponse;{$dtApiImport}{$resourceImport}
use {$modelClass};
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;{$exportImport}

class {$this->dn}Controller extends Controller
{
    public function index(): Response
    {
        return Inertia::render('{$indexPage}');
    }
{$dtApiMethod}
    public function create(): Response
    {
        return Inertia::render('{$createPage}');
    }

    public function store(Store{$this->dn}Request \$request, Create{$this->dn}Action \$action): RedirectResponse
    {
        \$dto = {$this->dn}DTO::fromArray(\$request->validated());
        \$action->execute(\$dto);

        return back()->with('success', 'Record created.');
    }

    public function data({$this->dn} \${$v}): ApiResponse
    {
        {$dataBody}
    }
{$showMethod}
    public function edit({$this->dn} \${$v}): Response
    {
        return Inertia::render('{$editPage}', [
            '{$idProp}' => {$idCast} \${$v}->id,
        ]);
    }

    public function update(Update{$this->dn}Request \$request, {$this->dn} \${$v}, Update{$this->dn}Action \$action): RedirectResponse
    {
        \$dto = {$this->dn}DTO::fromArray({$updateData});
        \$action->execute(\${$v}, \$dto);

        return back()->with('success', 'Record updated.');
    }

    public function destroy({$this->dn} \${$v}, Delete{$this->dn}Action \$action): RedirectResponse
    {
        try {
            \$action->execute(\${$v});

            return redirect()
                ->route('{$rn}.index')
                ->with('success', 'Record deleted.');
        } catch (\LogicException \$e) {
            return redirect()
                ->route('{$rn}.index')
                ->with('error', \$e->getMessage());
        }
    }
}
PHP);

        $this->step('  ✓ Admin Controller: <info>'.str_replace(base_path().'/', '', $path).'</info>');
    }

    private function createApiController(): void
    {
        $path = $this->controllerPath('Api');
        $v = $this->dnSnake;
        $rn = $this->dnPSnake;
        $fieldNames = collect($this->plainFields())->map(fn ($f) => "'{$f['name']}'")->implode(', ');
        $namespace = $this->controllerNamespace('Api');
        $actionsNamespace = $this->domainClassNamespace('Actions');
        $dtoNamespace = $this->domainClassNamespace('DTOs');
        $requestNamespace = $this->requestNamespace('Api');
        $modelClass = $this->modelClass();

        // only() would return one string of a translatable field. A media field is left
        // out: the DTO reads a missing key as "leave the files alone".
        $translations = collect($this->fieldsOfType('translatable'))
            ->map(fn (string $name) => "'{$name}' => \${$v}->getTranslations('{$name}')")
            ->implode(', ');
        $translations = $translations === '' ? '' : "\n            [{$translations}],";

        $indexBody = "to_api({$this->dn}::paginate())";
        $model = '$model';
        $record = "\${$v}";
        $mediaMethod = '';

        if ($this->fieldsOfType('media') !== []) {
            $indexBody = "to_api({$this->dn}::with('media')->paginate()->through(\$this->withMedia(...)))";
            $model = '$this->withMedia($model)';
            $record = "\$this->withMedia(\${$v})";
            $mediaMethod = <<<METHOD


    /**
     * The record as the API returns it, with its files as {field}_media.
     *
     * @return array<string, mixed>
     */
    private function withMedia({$this->dn} \${$v}): array
    {
        return [{$this->recordWithMedia($v)}];
    }
METHOD;
        }

        $this->putFile($path, <<<PHP
<?php

namespace {$namespace};

use {$actionsNamespace}\\Create{$this->dn}Action;
use {$actionsNamespace}\\Delete{$this->dn}Action;
use {$actionsNamespace}\\Update{$this->dn}Action;
use {$dtoNamespace}\\{$this->dn}DTO;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use {$requestNamespace}\\Store{$this->dn}Request;
use {$requestNamespace}\\Update{$this->dn}Request;
use App\Http\Responses\ApiResponse;
use {$modelClass};
use Illuminate\Http\JsonResponse;

class {$this->dn}Controller extends Controller
{
    public function index(): ApiResponse
    {
        return {$indexBody};
    }

    public function store(Store{$this->dn}Request \$request, Create{$this->dn}Action \$action): ApiResponse
    {
        \$dto = {$this->dn}DTO::fromArray(\$request->validated());
        \$model = \$action->execute(\$dto);

        return to_api({$model}, 'Record created.', 201);
    }

    public function show({$this->dn} \${$v}): ApiResponse
    {
        return to_api({$record});
    }

    public function update(Update{$this->dn}Request \$request, {$this->dn} \${$v}, Update{$this->dn}Action \$action): ApiResponse
    {
        \$merged = array_merge(
            \${$v}->only([{$fieldNames}]),{$translations}
            \$request->validated(),
        );

        \$dto = {$this->dn}DTO::fromArray(\$merged);
        \$model = \$action->execute(\${$v}, \$dto);

        return to_api({$model}, 'Record updated.');
    }

    public function destroy({$this->dn} \${$v}, Delete{$this->dn}Action \$action): ApiResponse|JsonResponse
    {
        try {
            \$action->execute(\${$v});
        } catch (\LogicException \$e) {
            throw ApiException::badRequest(\$e->getMessage());
        }

        return to_api(status: 204);
    }{$mediaMethod}
}
PHP);

        $this->step('  ✓ API Controller: <info>'.str_replace(base_path().'/', '', $path).'</info>');
    }

    /** Array items, as PHP source, of a record and its files; the raw relation stays hidden by the model. */
    private function recordWithMedia(string $variable): string
    {
        return collect($this->fieldsOfType('media'))
            ->map(fn (string $name) => "'{$name}_media' => \${$variable}->getMediaForForm('{$name}')")
            ->prepend("...\${$variable}->loadMissing('media')->toArray()")
            ->implode(', ');
    }

    private function appendAdminRoutes(): void
    {
        $path = base_path("routes/web/{$this->dnPSnake}-route.php");
        $controllerNamespace = $this->controllerNamespace('Admin');

        $dtApiRoute = $this->vueMode === 'full'
            ? "\n    Route::get('dt', 'dtApi')->name('dtApi');"
            : '';

        // Above the {param} routes, which would otherwise match it.
        if ($this->withExport) {
            $dtApiRoute .= "\n    Route::get('export', 'export')->name('export');";
        }

        foreach ($this->relationOptions() as $resource => $options) {
            $dtApiRoute .= "\n    Route::get('options/{$resource}', '{$options['action']}')->name('{$resource}.options');";
        }

        $exceptShow = $this->vueMode === 'full' ? "->except(['show'])" : '';

        $routeParam = '{'.$this->dnSnake.'}';

        // routes/web.php loads this one filename outside check.permission: it
        // was the old component showcase. The file has to bring its own guard.
        $guard = $this->dnPSnake === 'components' ? "->middleware('check.permission')" : '';

        $stub = <<<PHP
<?php

use {$controllerNamespace}\\{$this->dn}Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('{$this->dnPSnake}')->name('{$this->dnPSnake}.'){$guard}->controller({$this->dn}Controller::class)->group(function () {{$dtApiRoute}
    Route::get('{$routeParam}/data', 'data')->name('data');
});

Route::resource('{$this->dnPSnake}', {$this->dn}Controller::class){$exceptShow}{$guard};

PHP;

        $this->putFile($path, $stub);
        $this->step("  ✓ Admin routes: <info>routes/web/{$this->dnPSnake}-route.php</info>");
    }

    private function appendApiRoutes(): void
    {
        $path = base_path("routes/api/{$this->dnPSnake}-route.php");
        $controllerNamespace = $this->controllerNamespace('Api');

        $stub = <<<PHP
<?php

use {$controllerNamespace}\\{$this->dn}Controller;
use Illuminate\Support\Facades\Route;

Route::apiResource('{$this->dnPSnake}', {$this->dn}Controller::class);

PHP;

        $this->putFile($path, $stub);
        $this->step("  ✓ API routes: <info>routes/api/{$this->dnPSnake}-route.php</info>");
    }

    private function buildFormRequestImports(bool $updating): string
    {
        $imports = [];

        if ($this->hasUniqueField()) {
            $imports[] = 'use Illuminate\Validation\Rule;';
        }

        if ($this->hasField('password')) {
            $imports[] = 'use Illuminate\Validation\Rules\Password;';
        }

        if ($this->fieldsOfType('media') !== []) {
            $imports[] = 'use Lvntr\StarterKit\Rules\MediaItem;';
        }

        if ($this->fieldsOfType('translatable') !== []) {
            $imports[] = 'use Lvntr\StarterKit\Support\HasTranslatableRules;';
        }

        if ($imports === []) {
            return '';
        }

        return "\n".implode("\n", $imports);
    }

    private function hasUniqueField(): bool
    {
        return collect($this->plainFields())->contains(fn (array $field) => $this->shouldUseUniqueRule($field['name']));
    }

    private function shouldUseUniqueRule(string $fieldName): bool
    {
        return $fieldName === 'email' || str_ends_with($fieldName, '_number');
    }

    private function buildRequestRules(string $presence, bool $updating): string
    {
        return collect($this->fields)
            ->map(function (array $field) use ($presence, $updating): string {
                if ($field['type'] === 'translatable') {
                    return $this->translatableRuleLines($field['name'], $presence);
                }

                if ($field['type'] === 'media') {
                    $extensions = collect(self::MEDIA_EXTENSIONS)->map(fn (string $extension) => "'{$extension}'")->implode(', ');

                    return "            // Ids of the files to keep and new uploads. Missing key: files stay; null: all are removed.\n"
                        ."            '{$field['name']}' => ['nullable', 'array', 'max:".self::MEDIA_MAX_FILES."'],\n"
                        ."            '{$field['name']}.*' => [new MediaItem([{$extensions}], ".self::MEDIA_MAX_KILOBYTES.')],';
                }

                if ($field['name'] === 'password') {
                    if ($updating) {
                        // Never sent to the form, so an empty one means "not changed" and must not reach the update.
                        $rules = ['exclude_without:password', 'confirmed', 'Password::defaults()'];
                    } else {
                        $rules = ['required', 'confirmed', 'Password::defaults()'];
                    }

                    return $this->formatRuleLine($field['name'], $rules);
                }

                // `present`: a form that does not send the field must not empty it, and a
                // create must not replace the column's default with null unasked.
                $rules = $this->isNullable($field)
                    ? [...($updating || ($field['hasDefault'] ?? false) ? [$presence === 'sometimes' ? 'sometimes' : 'present'] : []), 'nullable']
                    : [$presence];

                if (isset($this->foreignKeys[$field['name']])) {
                    $related = $this->foreignKeys[$field['name']];
                    $keyRule = ['foreignId' => 'integer', 'foreignUuid' => 'uuid', 'foreignUlid' => 'ulid'][$this->foreignKeyMethodOf($field['name'], $related)];

                    return $this->formatRuleLine($field['name'], [...$rules, $keyRule, "exists:{$this->relatedTable($related)},{$this->relatedKey($related)}"]);
                }

                $rules[] = $this->valType($field['type']);

                if ($field['name'] === 'email') {
                    $rules[] = 'email';
                }

                if ($field['type'] === 'string') {
                    $rules[] = 'max:255';
                }

                if ($field['type'] === 'json') {
                    $rules[] = 'json';
                }

                if (in_array($field['type'], ['date', 'dateTime', 'timestamp'], true)) {
                    $rules[] = 'date';
                }

                if ($this->shouldUseUniqueRule($field['name'])) {
                    $rules[] = $updating
                        ? "Rule::unique('{$this->modelTable()}')->ignore(\$this->route('{$this->dnSnake}'))"
                        : "unique:{$this->modelTable()}";
                }

                return $this->formatRuleLine($field['name'], $rules);
            })
            ->implode("\n");
    }

    /** The primary content language is required, the others are optional. */
    private function translatableRuleLines(string $name, string $presence): string
    {
        if ($presence !== 'sometimes') {
            return "            ...\$this->translatableRules('{$name}', ['required', 'string', 'max:255']),";
        }

        // A language that is not sent keeps its text.
        return "            '{$name}' => ['sometimes', 'array'],\n"
            ."            ...\$this->translatableRules('{$name}', [], [\n"
            ."                'primary' => ['sometimes', 'required', 'string', 'max:255'],\n"
            ."                'optional' => ['sometimes', 'nullable', 'string', 'max:255'],\n"
            .'            ]),';
    }

    /**
     * @param  list<string>  $rules
     */
    private function formatRuleLine(string $fieldName, array $rules): string
    {
        $formattedRules = collect($rules)
            ->map(fn (string $rule) => str_contains($rule, '::') || str_contains($rule, '(') ? $rule : "'{$rule}'")
            ->implode(', ');

        return "            '{$fieldName}' => [{$formattedRules}],";
    }

    private function attributeLabel(string $fieldName): string
    {
        if (isset($this->foreignKeys[$fieldName])) {
            return Str::headline(class_basename($this->foreignKeys[$fieldName]));
        }

        return match ($fieldName) {
            'name' => 'Name',
            'email' => 'Email',
            'password' => 'Password',
            default => Str::title(str_replace('_', ' ', $fieldName)),
        };
    }

    private function valType(string $type): string
    {
        return match ($type) {
            'integer', 'int', 'bigInteger', 'unsignedBigInteger' => 'integer',
            'float', 'double', 'decimal' => 'numeric',
            'boolean', 'bool' => 'boolean',
            default => 'string',
        };
    }
}
