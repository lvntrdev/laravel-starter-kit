<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Requests\Admin\Webhook;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookHostNotFound;
use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookUrlRefused;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookUrlGuard;
use Lvntr\StarterKit\Facades\WebhookEvents;

/**
 * Adding and changing a webhook endpoint.
 *
 * The route already carries role:system_admin; authorize() repeats it so the
 * action stays closed if the route is ever misconfigured.
 */
class SaveWebhookEndpointRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasRole('system_admin');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $endpoint = $this->route('endpoint');
        $stored = $endpoint instanceof WebhookEndpoint ? $endpoint : null;

        return [
            'name' => ['required', 'string', 'max:100'],
            'url' => ['bail', 'required', 'string', 'max:2048', function (string $attribute, string $value, Closure $fail) use ($stored): void {
                // Checked again before every request, so a name that does not resolve
                // right now need not block a change to the other fields.
                if ($value === $stored?->url) {
                    return;
                }

                try {
                    app(WebhookUrlGuard::class)->resolve($value);
                } catch (WebhookUrlRefused|WebhookHostNotFound $e) {
                    $fail($e->getMessage());
                }
            }],
            // An event the app no longer registers may stay where it is already stored.
            'events' => ['bail', 'required', 'array', 'list', Rule::in([
                ...array_column(WebhookEvents::all(), 'key'),
                ...$stored->events ?? [],
            ])],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => __('sk-webhooks.fields.name'),
            'url' => __('sk-webhooks.fields.url'),
            'events' => __('sk-webhooks.fields.events'),
            'is_active' => __('sk-webhooks.fields.is_active'),
        ];
    }
}
