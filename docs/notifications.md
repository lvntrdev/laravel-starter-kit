# Notification Center

A bell in the admin topbar that shows the signed-in user's **database notifications**: an unread badge, a popover list, mark one / mark all as read. It is built on Laravel's standard `notifications` table and `Notifiable` trait, which the kit `User` model already uses.

Everything is scoped to the caller. Authorization is ownership, not a permission: every query runs through `$request->user()->notifications()`, so another user's notification id is a 404.

## Setup

```bash
php artisan migrate
```

The package ships the migration (`create_notifications_table`); it is loaded from `vendor/` and needs no publish step.

- If your app already has a `notifications` table (for example from `php artisan notifications:table`), the migration **skips** and leaves that table untouched.
- `notifiable_id` is a string, not an integer: kit users have UUID keys.
- `down()` is intentionally empty. `up()` may have skipped an app-owned table, so a rollback never drops `notifications`.

Fresh installs get the bell through `AdminHeader.vue`. An app that customised that file adds one line by hand, see `docs/UPGRADE.md`.

## Sending a Notification

Use a normal Laravel notification with the `database` channel. The bell reads this shape from the notification's `toArray()` / `toDatabase()` result:

| Key        | Type   | Notes                                                              |
| ---------- | ------ | ------------------------------------------------------------------ |
| `title`    | string | Headline of the row                                                |
| `body`     | string | Optional detail text                                               |
| `url`      | string | Optional link; only `http(s)` URLs are followed                    |
| `icon`     | string | Optional icon class                                                |
| `severity` | string | Optional severity                                                  |

All keys are optional and extra keys are kept. The `url` is opened in-app when it is on the same origin, otherwise as a normal navigation.

```php
namespace App\Notifications;

use Illuminate\Notifications\Notification;

class InvoicePaid extends Notification
{
    public function __construct(private readonly string $number, private readonly string $url) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Invoice paid',
            'body' => "Invoice {$this->number} was paid.",
            'url' => $this->url,
        ];
    }
}
```

```php
$user->notify(new InvoicePaid('INV-1042', url('/admin/invoices/1042')));
```

## Endpoints

All routes live under `/notifications`, in the `web` + `auth` + `verified` tier. They are not behind `check.permission`. Responses use the standard `ApiResponse` envelope; the shapes below are the `data` part.

| Method | Path                           | Route name                       | `data`                                                                                     |
| ------ | ------------------------------ | -------------------------------- | ------------------------------------------------------------------------------------------ |
| GET    | `/notifications`               | `notifications.list`             | `{ items: [{ id, type, data, read_at, created_at }], unread_count, pagination: { current_page, last_page, per_page, total } }` |
| GET    | `/notifications/unread-count`  | `notifications.unread-count`     | `{ unread_count }`                                                                         |
| POST   | `/notifications/{id}/read`     | `notifications.mark-read`        | `{ unread_count }`                                                                         |
| POST   | `/notifications/read-all`      | `notifications.mark-all-read`    | `{ unread_count: 0 }`                                                                      |

- `GET /notifications` accepts `page` and `per_page` (default 15, capped at 50), newest first.
- `items[].data` is whatever your notification returned; `read_at` and `created_at` are API-formatted dates.
- The two POST routes are throttled to 60 requests per minute.
- The list route is named `list`, not `index`, on purpose: `index` would derive the permission `notifications.read`, which is never seeded, and production would deny it. The four names are in `CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES`.

## The Bell

`SkNotificationBell` is mounted in `AdminHeader.vue`; its popover (`SkNotificationPanel`) loads lazily on the first open. State comes from the [`useNotifications`](./composables.md#usenotifications) composable.

- **Silent count failure.** The unread count refreshes on every admin page and fails quietly: a 500 (table not migrated yet), a redirect for an unverified user or a network error keeps the last known count. No toast, no retry.
- **Refresh on focus.** The count is read on every bell mount and again when the window regains focus or becomes visible, throttled to once per 30 seconds.
- **No realtime yet.** There is no polling interval and no push. The `reverb` install module exists, but notification push is not wired to it: a new notification shows up on the next page load or window focus.
- Opening a row marks it read and follows its `url`; opening the list itself does not mark anything read.
- The state is reset when the signed-in user changes.

## Overriding the Routes

The vendor routes (`src/routes/notifications.php`) are mounted automatically. To replace them, create `routes/web/notification-route.php` in your app: when that file exists the kit does not mount its own routes and your `routes/web.php` orchestrator loads yours. The file is not shipped by default.

Keep the four route names and the ownership scoping. If the override is loaded under `check.permission`, the names above are still treated as permission-free; an override that drops the per-user scoping drops that guard with it.

## Related

- [composables.md](./composables.md): `useNotifications`
- [UPGRADE.md](./UPGRADE.md): adding the bell to a customised `AdminHeader.vue`
