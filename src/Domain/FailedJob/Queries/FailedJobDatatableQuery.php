<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob\Queries;

use Lvntr\StarterKit\Domain\FailedJob\Models\FailedJob;
use Lvntr\StarterKit\Http\Resources\Admin\FailedJob\FailedJobResource;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;

/**
 * Query: Build the failed job datatable response, newest first.
 */
class FailedJobDatatableQuery
{
    public function response(): ApiResponse
    {
        return DatatableQueryBuilder::for(FailedJob::class)
            ->sortable(['id', 'connection', 'queue', 'failed_at'])
            ->filterable(['queue'])
            // Several jobs can fail within a second, so failed_at alone has no fixed order.
            ->defaultSort('-id')
            ->resource(FailedJobResource::class)
            ->response();
    }
}
