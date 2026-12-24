<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Resources\Admin\Webhook;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;

/**
 * Never holds the signing secret; the two answers that show it build it themselves.
 *
 * @mixin WebhookEndpoint
 */
class WebhookEndpointResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'events' => $this->events,
            'is_active' => $this->is_active,
            'created_at' => to_api_date($this->created_at),
        ];
    }
}
