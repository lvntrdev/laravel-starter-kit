<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Resources\Admin\Webhook;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;

/**
 * @mixin WebhookDelivery
 */
class WebhookDeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'endpoint_id' => $this->endpoint_id,
            'endpoint_name' => $this->endpoint->name,
            'event' => $this->event,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'response_status' => $this->response_status,
            'duration_ms' => $this->duration_ms,
            'error' => $this->error,
            'last_attempt_at' => to_api_date($this->last_attempt_at),
            'next_attempt_at' => to_api_date($this->next_attempt_at),
            'created_at' => to_api_date($this->created_at),
            'can_retry' => $this->canRetry(),
            // Left out where the query did not select them (the table).
            'payload' => $this->whenHas('payload'),
            'response_excerpt' => $this->whenHas('response_excerpt'),
        ];
    }
}
