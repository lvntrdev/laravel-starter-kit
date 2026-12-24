<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sensitive Setting Keys
    |--------------------------------------------------------------------------
    |
    | Settings listed here will be encrypted when stored in the database
    | and decrypted when retrieved. Use "group.key" notation.
    |
    */

    'sensitive_keys' => [
        'mail.password',
        'storage.spaces_secret',
        'storage.aws_secret',
        'storage.hetzner_secret',
        'storage.r2_secret',
        'turnstile.secret_key',
        'postman.api_key',
        'apidog.access_token',
        'social_login.google_client_secret',
        'social_login.github_client_secret',
        'social_login.microsoft_client_secret',
    ],

];
