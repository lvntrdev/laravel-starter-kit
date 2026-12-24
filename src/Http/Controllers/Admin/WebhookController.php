<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\Webhook\Actions\CreateWebhookEndpointAction;
use Lvntr\StarterKit\Domain\Webhook\Actions\DeleteWebhookEndpointAction;
use Lvntr\StarterKit\Domain\Webhook\Actions\RenewWebhookSecretAction;
use Lvntr\StarterKit\Domain\Webhook\Actions\RetryDeliveryAction;
use Lvntr\StarterKit\Domain\Webhook\Actions\SendTestWebhookAction;
use Lvntr\StarterKit\Domain\Webhook\Actions\UpdateWebhookEndpointAction;
use Lvntr\StarterKit\Domain\Webhook\DTOs\WebhookEndpointDTO;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\Queries\WebhookDeliveryDatatableQuery;
use Lvntr\StarterKit\Domain\Webhook\Queries\WebhookEndpointDatatableQuery;
use Lvntr\StarterKit\Domain\Webhook\Queries\WebhookEndpointFormQuery;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Http\Requests\Admin\Webhook\SaveWebhookEndpointRequest;
use Lvntr\StarterKit\Http\Resources\Admin\Webhook\WebhookDeliveryResource;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

/**
 * Settings > Webhooks. For system_admin only: deliveries hold personal data, and
 * whoever adds an endpoint can send data out of the app. The route carries the
 * role; every method and the FormRequest check it again.
 */
class WebhookController extends Controller
{
    public function endpoints(Request $request, WebhookEndpointDatatableQuery $query): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return $query->response();
    }

    public function form(Request $request, WebhookEndpointFormQuery $query, ?WebhookEndpoint $endpoint = null): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return to_api($query->get($endpoint));
    }

    public function add(SaveWebhookEndpointRequest $request, CreateWebhookEndpointAction $action): ApiResponse
    {
        $endpoint = $action->execute(WebhookEndpointDTO::fromArray($request->validated()));

        return $this->secretResponse($endpoint->secret, $this->message('created'))->status(201);
    }

    public function save(
        SaveWebhookEndpointRequest $request,
        WebhookEndpoint $endpoint,
        UpdateWebhookEndpointAction $action,
    ): ApiResponse {
        $action->execute($endpoint, WebhookEndpointDTO::fromArray($request->validated()));

        return to_api(message: $this->message('updated'));
    }

    public function remove(Request $request, WebhookEndpoint $endpoint, DeleteWebhookEndpointAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        $action->execute($endpoint);

        return to_api(message: $this->message('deleted'));
    }

    public function renewSecret(Request $request, WebhookEndpoint $endpoint, RenewWebhookSecretAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return $this->secretResponse($action->execute($endpoint), __('sk-webhooks.messages.secret_renewed'));
    }

    public function sendTest(Request $request, WebhookEndpoint $endpoint, SendTestWebhookAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        // Re-read: on the `sync` driver the outcome is already there.
        $delivery = $action->execute($endpoint)->refresh();

        return to_api(new WebhookDeliveryResource($delivery), __('sk-webhooks.messages.test_queued'));
    }

    public function deliveries(Request $request, WebhookDeliveryDatatableQuery $query): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return $query->response();
    }

    public function delivery(Request $request, WebhookDelivery $delivery): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        return to_api(new WebhookDeliveryResource($delivery));
    }

    public function retry(Request $request, WebhookDelivery $delivery, RetryDeliveryAction $action): ApiResponse
    {
        $this->authorizeSystemAdmin($request);

        $action->execute($delivery);

        return to_api(new WebhookDeliveryResource($delivery->refresh()), __('sk-webhooks.messages.retry_queued'));
    }

    private function authorizeSystemAdmin(Request $request): void
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->hasRole('system_admin')) {
            throw ApiException::forbidden();
        }
    }

    private function secretResponse(#[\SensitiveParameter] string $secret, string $message): ApiResponse
    {
        return ApiResponse::success(['secret' => $secret], $message)->headers([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
        ]);
    }

    private function message(string $event): string
    {
        return __("sk-message.{$event}", ['entity' => __('sk-webhooks.entity')]);
    }
}
