<?php

namespace Lvntr\StarterKit\Domain\User\Listeners;

use Illuminate\Database\Eloquent\Model;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/**
 * Record an added or deleted passkey in the activity log.
 *
 * Not queued, unlike the other audit listeners: a queued PasskeyDeleted would
 * look up a row that no longer exists, and the entry would be lost.
 *
 * Passkeys removed by RevokeUserAccessAction fire no event; their number is in
 * that action's log line.
 */
class LogPasskeyChange
{
    public function handle(PasskeyRegistered|PasskeyDeleted $event): void
    {
        $registered = $event instanceof PasskeyRegistered;
        $logger = activity('audit');

        if ($event->user instanceof Model) {
            $logger->performedOn($event->user);
        }

        // Named fields only: the model's array form contains `credential`.
        $logger
            ->event($registered ? 'created' : 'deleted')
            ->withProperties([
                'passkey_id' => $event->passkey->getKey(),
                'name' => $event->passkey->name,
                'authenticator' => $event->passkey->authenticator,
            ])
            ->log($registered ? 'Passkey added' : 'Passkey deleted');
    }
}
