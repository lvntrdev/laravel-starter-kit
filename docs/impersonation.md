# User Impersonation ("Sign in as user")

Lets an authorised operator see the panel through another user's eyes and return to their own account in one click. **Opt-in: it is off by default.** With the feature off, the start endpoint answers `404`, exactly as if it did not exist.

## Enabling

```dotenv
STARTER_KIT_IMPERSONATION_ENABLED=true
```

`config/starter-kit.php`:

```php
'impersonation' => [
    'enabled' => filter_var(env('STARTER_KIT_IMPERSONATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'roles' => ['system_admin'],
],
```

- `enabled` — master switch. Only a boolean-true value (`true`, `1`, `"true"`, `"on"`, `"yes"`) turns it on; anything else, including a typo, keeps it off.
- `roles` — role **names** whose holders may start an impersonation. An empty array lets nobody impersonate.

An app that published `config/starter-kit.php` before this feature has no `impersonation` block; the kit then falls back to the same defaults (off, `system_admin`). Add the block to change them.

Once enabled, users with a permitted role see a **Sign in as user** action on each row of the Users table. While impersonating, a banner at the top of every admin page names the account and has a **Return to my account** button.

## The six security rules

1. **Off means 404.** With the feature disabled, starting an impersonation looks like a missing route. Leaving is never gated on the flag, so switching the feature off mid-session cannot strand an operator inside another account.
2. **Only configured roles, no nesting.** The actor must hold one of the `roles`. A user who is already impersonating cannot start a second impersonation.
3. **Target rules.** You cannot impersonate yourself, a `system_admin`, or an inactive user (soft-deleted, or a status in `security.active_status_denied`). Every role of the target must rank strictly below the actor's highest role (larger `sort_order`), so an equal-rank peer is refused, and the target may not hold a permission the actor lacks. `system_admin` actors skip these two checks only.
4. **A clean session switch.** The session id and CSRF token are rotated, no "remember me" cookie is issued for the target, and the operator's recent password confirmation is dropped. Leaving restores the operator, or logs the browser out completely when the operator has since been deleted, deactivated, or had their password changed (a reset or "log out other devices" from any browser). An impersonating session re-checks the operator on every request, including whether they still hold one of the `roles`. If the impersonated account is deactivated, the operator gets their own session back. If the target gains a role or permission that rule 3 refuses, the impersonation ends on the next request.
5. **Sensitive actions are blocked.** See below.
6. **Everything is audited.** See below.

## Blocked actions

While impersonating, these routes are refused (matched by route name). JSON clients get a `403`; page requests are sent back with an error message.

| Route name | What it protects |
| --- | --- |
| `user-password.update`, `user-profile-information.update` | The target's password and identity |
| `two-factor.*` | Every two-factor route |
| `passkey.*` | Passkeys (when enabled) |
| `password.confirm*` | Password confirmation, so no confirmation-gated action can be reached as the target |
| `browser-sessions.destroy` | Ending the target's other sessions |
| `api-tokens.store`, `api-tokens.destroy` | Personal access tokens |
| `api-clients.store`, `api-clients.update`, `api-clients.destroy` | OAuth clients |
| `passport.*` | Passport's own `/oauth/*` routes: an approval issues tokens that outlive the impersonation |
| `impersonation.start` | Nested impersonation |
| `datatable-exports.start` | Starting a queued CSV export: it would finish and notify the target after you leave |
| `datatable-views.share` | Sharing a saved table view: the team would still see it after you leave. For the same reason a view that is already shared cannot be overwritten or deleted |
| `social-login.redirect`, `social-login.callback`, `social-login.link`, `social-login.unlink` | Linked Google, GitHub and Microsoft accounts: a linked account can sign in after you leave. Reading the list stays allowed |
| `settings.webhooks.add`, `settings.webhooks.save`, `settings.webhooks.remove`, `settings.webhooks.secret`, `settings.webhooks.test`, `settings.webhooks.deliveries.retry` | Webhook endpoints and their signing secret: an endpoint keeps receiving data after you leave. Reading the tables stays allowed |
| `settings.failed-jobs.retry-all`, `settings.failed-jobs.flush`, `settings.failed-jobs.retry`, `settings.failed-jobs.remove` | Retrying and deleting failed jobs: neither can be undone. Reading the table stays allowed |
| `settings.backups.start`, `settings.backups.download`, `settings.backups.remove` | Backups: an archive holds the database and the app's keys. Reading the list stays allowed |
| `settings.maintenance.enable`, `settings.maintenance.disable` | Starting and ending maintenance mode: it reaches every user and outlives the impersonation |
| `users.update`, `users.destroy` — only when `{user}` is the impersonated account | The target's own password and email through user management (editing other users stays allowed) |

The list is `PreventDuringImpersonation::BLOCKED_ROUTES`. If you **rename** one of these routes in your app, the new name is not blocked: add it to a copy of the middleware list yourself. The "password expired" redirect (`EnsurePasswordNotExpired`) is skipped while impersonating, because the password form it points to is blocked.

## Audit entries

Two entries are written to the `audit` activity log:

| Event | Written when | Causer | Subject |
| --- | --- | --- | --- |
| `impersonation.start` | Before the switch (a failed write aborts it) | The operator | The impersonated user |
| `impersonation.stop` | On leave, or when the session is ended because the operator lost the right, or the target was deactivated or promoted | The operator | The impersonated user |

Properties hold the IP address and user agent only. No credentials are stored.

Every other activity row written while impersonating has the impersonated user as causer, plus the operator's id in `properties.impersonator_id`. Rows written by queued listeners carry it too.

## Routes

| Name | Method and path | Notes |
| --- | --- | --- |
| `impersonation.start` | `POST /impersonation/{user}` | `web`, `auth`, and `verified` while email verification is on; throttled to 10 per minute |
| `impersonation.leave` | `POST /impersonation/leave` | Drops `verified`, so an unverified target cannot lock the operator out |

There is no resource permission on these routes; authorization is the rules above. Both names are treated as permission-free by `CheckResourcePermission`.

## Overriding the routes

The kit does not copy a route file into your app. To replace the vendor routes, create `routes/web/impersonation-route.php`; when it exists the kit loads it instead of mounting its own. Keep both route names, register `leave` **before** `{user}` (both are `POST` under the same prefix, and the wildcard would otherwise capture "leave"), and keep `verified` off `leave`.

## Frontend

The banner (`SkImpersonationBanner`) is mounted in `AdminLayout.vue`; the row action lives in `Admin/Users/Index.vue`. Both read the shared Inertia prop `impersonation` (`enabled`, `can_start`, `active`, `impersonator`, `started_at`). The prop only drives the UI: every rule is re-checked on the server. An app that customised those files adds the snippets by hand, see `docs/UPGRADE.md`.
