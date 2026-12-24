<?php

return [
    'title' => 'Backups',
    'tab_description' => 'Take, download and delete backups',
    'subtitle' => 'Backups of the application and its database.',
    'entity' => 'Backup',
    'start' => 'Back up now',
    'download' => 'Download',
    'delete' => 'Delete',
    'empty' => 'There is no backup yet.',
    'newest' => 'Newest',
    'last_run' => 'Last backup',
    'disk_errors_title' => 'Some disks cannot be read',

    'not_installed' => [
        'title' => 'The backup package is not installed',
        'description' => 'This screen works with spatie/laravel-backup. Install it with the command below, then set the disks in config/backup.php.',
    ],

    'fields' => [
        'created_at' => 'Date',
        'disk' => 'Disk',
        'name' => 'File',
        'size' => 'Size',
        'status' => 'Status',
        'requested_at' => 'Started at',
        'finished_at' => 'Finished at',
    ],

    'status' => [
        'queued' => 'Waiting in the queue',
        'running' => 'Running',
        'succeeded' => 'Completed',
        'failed' => 'Failed',
    ],

    'confirm' => [
        'download' => 'The archive holds the database and the .env file with all keys of the application. Keep it in a safe place.',
        'delete' => '":name" will be deleted from the disk ":disk". This cannot be undone.',
        'delete_newest' => 'This is your newest backup.',
    ],

    'messages' => [
        'started' => 'The backup has been queued.',
    ],

    'blocked' => [
        'not_installed' => 'The package spatie/laravel-backup is not installed.',
        'queue' => 'The queue connection ":connection" runs jobs inside the web request or does not keep them, and a backup would be cut off there. Use a real queue such as "database" or "redis" and start a worker.',
        'active' => 'A backup is already waiting or running.',
    ],

    'run_errors' => [
        'failed' => 'The backup failed. The logs show the reason.',
        'locked' => 'Another backup was running, so this one did not start. After a backup that was cut off this can take up to an hour to clear.',
        'interrupted' => 'The backup did not finish in time. Check that a queue worker is running, and see the logs.',
    ],

    'errors' => [
        'not_found' => 'This backup is no longer there, or its disk cannot be read.',
        'busy' => 'Another request is using the backups. Try again in a moment.',
        'not_queued' => 'The backup could not be queued. The logs show the reason.',
        'state_not_saved' => 'The cache store did not keep the state of the backup, so it was not started. Check CACHE_STORE and that the store can be written to.',
        'not_readable' => 'The disk did not give the file. The logs show the reason.',
        'download_while_written' => 'This backup may still be being written. Try again in a minute.',
        'delete_while_active' => 'A backup is waiting or running. Delete once it has finished.',
        'not_deleted' => 'The backup could not be deleted and is still there. The logs show the reason.',
    ],
];
