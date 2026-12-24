<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Queries;

use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Http\Resources\Admin\Webhook\WebhookEndpointResource;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;

/**
 * Query: Build the webhook endpoint datatable response.
 */
class WebhookEndpointDatatableQuery
{
    public function response(): ApiResponse
    {
        return DatatableQueryBuilder::for(WebhookEndpoint::class)
            ->searchable(['name', 'url'])
            ->sortable(['id', 'name', 'url', 'is_active', 'created_at'])
            ->filterable(['is_active'])
            ->defaultSort('name')
            ->resource(WebhookEndpointResource::class)
            ->response();
    }
}
