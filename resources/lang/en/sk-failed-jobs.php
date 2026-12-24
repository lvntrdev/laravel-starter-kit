<?php

return [
    'title' => 'Failed jobs',
    'tab_description' => 'Queued work that did not finish',
    'subtitle' => 'Background jobs that failed. Retry them once the cause is fixed, or delete them.',
    'entity' => 'Failed job',
    'unknown_job' => 'Unknown job',
    'unavailable_title' => 'Failed jobs cannot be shown',
    'empty' => 'No job has failed.',
    'all_queues' => 'All queues',
    'show_detail' => 'Show details',
    'detail_title' => 'Failed job details',
    'retry' => 'Retry',
    'retry_all' => 'Retry all',
    'delete' => 'Delete',
    'delete_all' => 'Delete all',
    'retry_unavailable' => 'This job cannot be retried: its queue connection does not keep jobs, is no longer configured, or the stored job cannot be read.',

    'fields' => [
        'name' => 'Job',
        'connection' => 'Connection',
        'queue' => 'Queue',
        'failed_at' => 'Failed at',
        'error' => 'Error',
        'exception' => 'Full error text',
    ],

    'confirm' => [
        'retry' => '":name" will be put back on its queue and run again.',
        'retry_all' => ':count failed job(s) will be put back on their queues and run again, whichever queue is selected in the filter. At most 500 are taken at a time, and jobs that cannot be retried stay in the list.',
        'delete' => '":name" will be deleted. It cannot be retried afterwards, and this cannot be undone.',
        'delete_all' => ':count failed job(s) will be deleted, whichever queue is selected in the filter. They cannot be retried afterwards, and this cannot be undone.',
    ],

    'messages' => [
        'retried' => 'The job is back on its queue.',
        'retried_all' => ':count job(s) are back on their queues.',
        'skipped' => ':count job(s) cannot be retried and stayed in the list.',
        'remaining' => ':count job(s) are still waiting for a retry.',
        'flushed' => ':count failed job(s) deleted.',
    ],

    'unavailable' => [
        'driver' => 'This screen reads failed jobs from a database table, but queue.failed.driver is ":driver". Set it to "database-uuids" to use this screen.',
        'table' => 'The table ":table" does not exist. Run the migrations to create it.',
    ],

    'errors' => [
        'not_found' => 'This failed job is no longer there. It may have been retried or deleted already.',
        'busy' => 'Another retry or delete is running. Try again in a moment.',
        'connection_not_retryable' => 'This job cannot be retried: the queue connection ":connection" is not configured or does not keep jobs, so the job would be lost.',
        'payload_unreadable' => 'This job cannot be retried: the stored job cannot be read.',
        'payload_other_driver' => 'This job cannot be retried: it was stored by another queue driver than the one ":connection" uses now, so it would be lost.',
        'push_failed' => 'The job could not be queued and stays in the list. Reason: :reason',
        'not_retried' => 'The job could not be retried and stays in the list.',
    ],
];
