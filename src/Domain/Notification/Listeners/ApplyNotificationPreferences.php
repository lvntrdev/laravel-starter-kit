<?php

namespace Lvntr\StarterKit\Domain\Notification\Listeners;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Events\NotificationSending;
use Lvntr\StarterKit\Domain\Notification\NotificationPreferences;
use Lvntr\StarterKit\Domain\Notification\NotificationTypeRegistry;
use Throwable;

/**
 * Drops a channel the recipient switched off. Laravel asks per channel, in the
 * worker for a queued notification, and skips the channel on `false`.
 *
 * Null, not true, lets the notification through: Laravel stops at the first
 * non-null answer, and `true` would silence a listener of the app.
 */
class ApplyNotificationPreferences
{
    public function __construct(
        private readonly NotificationTypeRegistry $registry,
        private readonly NotificationPreferences $preferences,
    ) {}

    public function handle(NotificationSending $event): ?bool
    {
        $target = $this->registry->controls($event->notification, $event->channel);

        if ($target === null || ! $event->notifiable instanceof Model) {
            return null;
        }

        // A preference is never a reason to lose a notification: if it cannot
        // be read (table not migrated yet), send.
        try {
            return $this->preferences->isMuted($event->notifiable, $target['type'], $target['channel']) ? false : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
