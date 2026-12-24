<?php

return [
    'title' => 'Maintenance Mode',
    'tab_description' => 'Close the site to visitors while you work on it',
    'subtitle' => 'Close the site for a while and open it again when you are done.',
    'enable' => 'Start maintenance',
    'disable' => 'End maintenance',
    'recovery' => 'If you can no longer get in, run "php artisan up" on the server.',
    'single_server' => 'If the site runs on more than one server, only this server closes. With APP_MAINTENANCE_DRIVER=cache and a cache shared by the servers, all of them close.',
    'banner' => 'Maintenance mode is on. Visitors cannot use the site.',

    'status' => [
        'on' => 'The site is in maintenance',
        'off' => 'The site is open',
    ],

    'effects' => [
        'title' => 'During maintenance',
        'visitors' => 'Visitors and the API get a 503 answer.',
        'queue' => 'Queued jobs wait and run afterwards.',
        'schedule' => 'Scheduled tasks that fall into this time are skipped and do not run later.',
    ],

    'link' => [
        'label' => 'Access link',
        'copy' => 'Copy link',
        'copied' => 'Link copied.',
        'copy_failed' => 'The link could not be copied. Select it and copy it by hand.',
        'hint' => 'Whoever opens this link can use the site for 12 hours. It does not sign anyone in. Your own access lasts 12 hours too; open the link again after that.',
        'ends' => 'The link stops working when maintenance ends.',
        'missing' => 'Maintenance was started without an access link, so there is no link to share.',
    ],

    'confirm' => [
        'enable' => [
            'title' => 'Start maintenance?',
            'message' => 'The site closes for everyone else right away. You stay in with this browser.',
        ],
        'disable' => [
            'title' => 'End maintenance?',
            'message' => 'The site opens for everyone right away and the access link stops working.',
        ],
    ],

    'messages' => [
        'enabled' => 'Maintenance has started.',
        'disabled' => 'Maintenance has ended. The site is open.',
    ],

    'errors' => [
        'already_active' => 'The site is already in maintenance.',
        'busy' => 'Another administrator is starting or ending maintenance right now. Try again in a moment.',
        'not_enabled' => 'Maintenance could not be started. The logs show the reason.',
        'not_disabled' => 'Maintenance could not be ended. The logs show the reason. You can also run "php artisan up" on the server.',
        'load_failed' => 'The maintenance status could not be loaded.',
    ],
];
