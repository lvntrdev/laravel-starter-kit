<?php

namespace Lvntr\StarterKit\Domain\Notification;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The channels one user switched off. Stored as opt-outs: no row, no veto.
 */
class NotificationPreferences
{
    private const TABLE = 'notification_opt_outs';

    public function __construct(private readonly NotificationTypeRegistry $registry) {}

    /**
     * The matrix for the profile page.
     *
     * @return list<array{key: string, label: string, description: string|null, channels: array<string, bool>}>
     */
    public function for(Model $notifiable): array
    {
        $muted = $this->rows($notifiable)->get(['type', 'channel'])
            ->mapWithKeys(static fn (object $row): array => ["{$row->type}.{$row->channel}" => true]);

        return array_map(static fn (array $type): array => [
            ...$type,
            'channels' => array_combine($type['channels'], array_map(
                static fn (string $channel): bool => ! $muted->has("{$type['key']}.{$channel}"),
                $type['channels'],
            )),
        ], $this->registry->all());
    }

    /**
     * Store the choices sent; types and channels that are not registered are
     * ignored, and those left out of the request keep their value.
     *
     * @param  array<string, array<string, bool>>  $choices  type => channel => wanted
     */
    public function save(Model $notifiable, array $choices): void
    {
        DB::transaction(function () use ($notifiable, $choices): void {
            foreach ($this->registry->all() as $type) {
                foreach ($type['channels'] as $channel) {
                    $wanted = $choices[$type['key']][$channel] ?? null;

                    if ($wanted === null) {
                        continue;
                    }

                    if ($wanted) {
                        $this->rows($notifiable)->where('type', $type['key'])->where('channel', $channel)->delete();
                    } else {
                        // Ignore: two tabs may save the same choice at once.
                        DB::table(self::TABLE)->insertOrIgnore([
                            ...$this->owner($notifiable),
                            'type' => $type['key'],
                            'channel' => $channel,
                            'created_at' => now(),
                        ]);
                    }
                }
            }
        });
    }

    public function isMuted(Model $notifiable, string $type, string $channel): bool
    {
        return $this->rows($notifiable)->where('type', $type)->where('channel', $channel)->exists();
    }

    private function rows(Model $notifiable): Builder
    {
        return DB::table(self::TABLE)->where($this->owner($notifiable));
    }

    /**
     * @return array{notifiable_type: string, notifiable_id: string}
     */
    private function owner(Model $notifiable): array
    {
        return [
            'notifiable_type' => $notifiable->getMorphClass(),
            'notifiable_id' => (string) $notifiable->getKey(),
        ];
    }
}
