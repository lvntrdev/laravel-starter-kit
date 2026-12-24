<?php

namespace Lvntr\StarterKit\Domain\Setting;

use Illuminate\Support\Carbon;

/**
 * The announcement an administrator shows to every signed-in user
 * (Settings > Announcement).
 *
 * Read through the vendor SettingService, which is also what the settings write
 * uses, so an app that ejected its own copy reads what was saved.
 */
final class SystemBanner
{
    public const SETTINGS_GROUP = 'system_banner';

    public const SEVERITIES = ['info', 'warn', 'danger'];

    /**
     * The banner to show right now, or null.
     *
     * Part of the shared Inertia data, so it must never throw: a missing or
     * unreadable settings table means no banner.
     *
     * While the site is down it is a fixed warning instead: whoever is still
     * inside must not forget that nobody else is.
     *
     * @return array{version: string, message: string, severity: string, dismissible: bool}|null
     */
    public static function current(): ?array
    {
        try {
            if (app()->maintenanceMode()->active()) {
                return [
                    'version' => 'maintenance',
                    'message' => (string) __('sk-maintenance.banner'),
                    'severity' => 'warn',
                    'dismissible' => false,
                ];
            }

            $stored = app(SettingService::class)->getGroup(self::SETTINGS_GROUP);
            $message = trim((string) ($stored['message'] ?? ''));

            if (($stored['enabled'] ?? '0') !== '1' || $message === '' || ! self::isWithinWindow($stored)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        $severity = self::severity($stored['severity'] ?? null);

        return [
            // Changes with the content: a user who closed the banner sees it
            // again once it says something new or is planned for another time.
            'version' => substr(hash('sha256', (string) json_encode([
                $message, $severity, $stored['starts_at'] ?? null, $stored['ends_at'] ?? null,
            ])), 0, 16),
            'message' => $message,
            'severity' => $severity,
            'dismissible' => ($stored['dismissible'] ?? '1') === '1',
        ];
    }

    public static function severity(mixed $value): string
    {
        return in_array($value, self::SEVERITIES, true) ? $value : self::SEVERITIES[0];
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    private static function isWithinWindow(array $stored): bool
    {
        $startsAt = $stored['starts_at'] ?? null;
        $endsAt = $stored['ends_at'] ?? null;

        return (blank($startsAt) || Carbon::parse($startsAt)->isPast())
            && (blank($endsAt) || Carbon::parse($endsAt)->isFuture());
    }
}
