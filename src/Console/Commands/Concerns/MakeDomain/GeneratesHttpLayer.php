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
        $required = $this->buildRequestRules('required', false);
        $updateMode = $layer === 'Api' ? 'sometimes' : 'required';
        $updateRules = $this->buildRequestRules($updateMode, true);
        $attrs = collect($this->fields)->map(fn ($f) => "            '{$f['name']}' => '{$this->attributeLabel($f['name'])}',")->implode("\n");
        $namespace = $this->requestNamespace($layer);

        $this->putFile("{$dir}/Store{$this->dn}Request.php", <<<PHP
<?php

namespace {$namespace};

use Illuminate\Foundation\Http\FormRequest;{$storeImports}

class Store{$this->dn}Request extends FormRequest
{
    public function authorize(): bool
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
    public function authorize(): bool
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

        $this->line("  ✓ {$layer} FormRequests: <info>Store, Update</info>");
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
        $resourceImport = '';
        $dataBody = "return to_api(\${$v});";
        $idProp = Str::camel($this->dn).'Id';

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

            $dataBody = "return to_api(['{$v}' => new {$this->dn}Resource(\${$v})]);";
        }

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
use Inertia\Response;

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
            '{$idProp}' => (string) \${$v}->id,
        ]);
    }

    public function update(Update{$this->dn}Request \$request, {$this->dn} \${$v}, Update{$this->dn}Action \$action): RedirectResponse
    {
        \$dto = {$this->dn}DTO::fromArray(\$request->validated());
        \$action->execute(\${$v}, \$dto);

        return redirect()
            ->route('{$rn}.index')
            ->with('success', 'Record updated.');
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

        $this->line('  ✓ Admin Controller: <info>'.str_replace(base_path().'/', '', $path).'</info>');
    }

    private function createApiController(): void
    {
        $path = $this->controllerPath('Api');
        $v = $this->dnSnake;
        $rn = $this->dnPSnake;
        $fieldNames = collect($this->fields)->map(fn ($f) => "'{$f['name']}'")->implode(', ');
        $namespace = $this->controllerNamespace('Api');
        $actionsNamespace = $this->domainClassNamespace('Actions');
        $dtoNamespace = $this->domainClassNamespace('DTOs');
        $requestNamespace = $this->requestNamespace('Api');
        $modelClass = $this->modelClass();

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
        return to_api({$this->dn}::paginate());
    }

    public function store(Store{$this->dn}Request \$request, Create{$this->dn}Action \$action): ApiResponse
    {
        \$dto = {$this->dn}DTO::fromArray(\$request->validated());
        \$model = \$action->execute(\$dto);

        return to_api(\$model, 'Record created.', 201);
    }

    public function show({$this->dn} \${$v}): ApiResponse
    {
        return to_api(\${$v});
    }

    public function update(Update{$this->dn}Request \$request, {$this->dn} \${$v}, Update{$this->dn}Action \$action): ApiResponse
    {
        \$merged = array_merge(
            \${$v}->only([{$fieldNames}]),
            \$request->validated(),
        );

        \$dto = {$this->dn}DTO::fromArray(\$merged);
        \$model = \$action->execute(\${$v}, \$dto);

        return to_api(\$model, 'Record updated.');
    }

    public function destroy({$this->dn} \${$v}, Delete{$this->dn}Action \$action): ApiResponse|JsonResponse
    {
        try {
            \$action->execute(\${$v});
        } catch (\LogicException \$e) {
            throw ApiException::badRequest(\$e->getMessage());
        }

        return to_api(status: 204);
    }
}
PHP);

        $this->line('  ✓ API Controller: <info>'.str_replace(base_path().'/', '', $path).'</info>');
    }

    private function appendAdminRoutes(): void
    {
        $path = base_path("routes/web/{$this->dnPSnake}-route.php");
        $controllerNamespace = $this->controllerNamespace('Admin');

        $dtApiRoute = $this->vueMode === 'full'
            ? "\n    Route::get('dt', 'dtApi')->name('dtApi');"
            : '';

        $exceptShow = $this->vueMode === 'full' ? "->except(['show'])" : '';

        $routeParam = '{'.$this->dnSnake.'}';

        $stub = <<<PHP
<?php

use {$controllerNamespace}\\{$this->dn}Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('{$this->dnPSnake}')->name('{$this->dnPSnake}.')->controller({$this->dn}Controller::class)->group(function () {{$dtApiRoute}
    Route::get('{$routeParam}/data', 'data')->name('data');
});

Route::resource('{$this->dnPSnake}', {$this->dn}Controller::class){$exceptShow};

PHP;

        $this->putFile($path, $stub);
        $this->line("  ✓ Admin routes: <info>routes/web/{$this->dnPSnake}-route.php</info>");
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
        $this->line("  ✓ API routes: <info>routes/api/{$this->dnPSnake}-route.php</info>");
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

        if ($imports === []) {
            return '';
        }

        return "\n".implode("\n", $imports);
    }

    private function hasUniqueField(): bool
    {
        return collect($this->fields)->contains(fn (array $field) => $this->shouldUseUniqueRule($field['name']));
    }

    private function shouldUseUniqueRule(string $fieldName): bool
    {
        return $fieldName === 'email' || str_ends_with($fieldName, '_number');
    }

    private function buildRequestRules(string $presence, bool $updating): string
    {
        return collect($this->fields)
            ->map(function (array $field) use ($presence, $updating): string {
                $rules = [$presence];

                if ($field['name'] === 'password') {
                    if ($updating) {
                        $rules = ['nullable', 'confirmed', 'Password::defaults()'];
                    } else {
                        $rules = ['required', 'confirmed', 'Password::defaults()'];
                    }

                    return $this->formatRuleLine($field['name'], $rules);
                }

                $rules[] = $this->valType($field['type']);

                if ($field['name'] === 'email') {
                    $rules[] = 'email';
                }

                if (in_array($field['type'], ['string', 'text', 'longText'], true)) {
                    $rules[] = 'max:255';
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
