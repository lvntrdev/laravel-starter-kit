<?php

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use App\Models\Definition;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\Definition\Actions\CreateDefinitionItemAction;
use Lvntr\StarterKit\Domain\Definition\Actions\DeleteDefinitionItemAction;
use Lvntr\StarterKit\Domain\Definition\Actions\ReorderDefinitionItemsAction;
use Lvntr\StarterKit\Domain\Definition\Actions\UpdateDefinitionItemAction;
use Lvntr\StarterKit\Domain\Definition\DTOs\DefinitionItemDTO;
use Lvntr\StarterKit\Domain\Definition\Queries\DefinitionDictionariesQuery;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Requests\Admin\Definition\ReorderDefinitionItemsRequest;
use Lvntr\StarterKit\Http\Requests\Admin\Definition\StoreDefinitionItemRequest;
use Lvntr\StarterKit\Http\Requests\Admin\Definition\UpdateDefinitionItemRequest;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

/**
 * Settings > Definitions. Definitions are a setting, not a resource: reads need
 * settings.read, writes settings.update (route middleware, repeated here and in
 * the FormRequests). The system lock is enforced inside the actions.
 */
class DefinitionManagementController extends Controller
{
    public function list(Request $request, DefinitionDictionariesQuery $query): ApiResponse
    {
        if (! ($request->user()?->can('settings.read') ?? false)) {
            throw ApiException::forbidden();
        }

        return to_api([
            'languages' => (array) config('app.languages', []),
            'dictionaries' => $query->get(),
        ]);
    }

    public function add(StoreDefinitionItemRequest $request, CreateDefinitionItemAction $action): ApiResponse
    {
        $row = $action->execute(DefinitionItemDTO::fromArray($request->validated()));

        return to_api(['key' => $row->key], $this->message('created'))->status(201);
    }

    public function save(
        UpdateDefinitionItemRequest $request,
        Definition $definition,
        UpdateDefinitionItemAction $action,
    ): ApiResponse {
        $action->execute($definition, DefinitionItemDTO::fromArray($request->validated()));

        return to_api(message: $this->message('updated'));
    }

    public function remove(Request $request, Definition $definition, DeleteDefinitionItemAction $action): ApiResponse
    {
        if (! ($request->user()?->can('settings.update') ?? false)) {
            throw ApiException::forbidden();
        }

        $action->execute($definition);

        return to_api(message: $this->message('deleted'));
    }

    public function reorder(ReorderDefinitionItemsRequest $request, ReorderDefinitionItemsAction $action): ApiResponse
    {
        $action->execute($request->validated('key'), $request->validated('values'));

        return to_api(message: __('sk-message.saved'));
    }

    private function message(string $event): string
    {
        return __("sk-message.{$event}", ['entity' => __('sk-definitions.entity')]);
    }
}
