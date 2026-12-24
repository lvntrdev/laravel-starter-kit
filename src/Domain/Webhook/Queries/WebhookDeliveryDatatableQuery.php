<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Queries;

use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Http\Resources\Admin\Webhook\WebhookDeliveryResource;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;

/**
 * Query: Build the webhook delivery datatable response, newest first.
 */
class WebhookDeliveryDatatableQuery
{
    public function response(): ApiResponse
    {
        // Without `payload` and `response_excerpt`: they are large and hold personal data.
        $query = WebhookDelivery::query()->select([
            'id', 'uuid', 'endpoint_id', 'event', 'status', 'attempts', 'response_status', 'duration_ms',
            'error', 'last_attempt_at', 'next_attempt_at', 'created_at', 'updated_at',
        ]);

        return DatatableQueryBuilder::for($query)
            ->with(['endpoint:id,name'])
            ->sortable(['id', 'event', 'status', 'attempts', 'response_status', 'duration_ms', 'last_attempt_at', 'created_at'])
            ->filterable(['endpoint_id', 'event', 'status'])
            // One event creates several rows within a second, so created_at alone has no fixed order.
            ->defaultSort('-id')
            ->resource(WebhookDeliveryResource::class)
            ->response();
    }
}
