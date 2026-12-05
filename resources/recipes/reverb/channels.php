<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Written by `sk:install --modules=reverb` before `install:broadcasting`
| runs (which keeps an existing routes/channels.php). Laravel's default
| callback compares `(int)` casts of the ids; kit users have UUID keys, and
| two different UUIDs can cast to the same integer — so compare as strings.
|
*/

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->getKey() === (string) $id;
});
