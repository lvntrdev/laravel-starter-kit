# End-to-End Smoke Testing (Playwright)

This is developer-facing documentation for the package repository itself — it has nothing to do with a consumer app's test suite, and none of the files it describes ship to consumers.

## What this suite covers

Ten Playwright specs drive a real Chromium browser through the kit's critical paths, each through the installed app.

`admin-smoke.spec.ts`:

1. Log in with a seeded admin account.
2. Create a uniquely-named user and confirm it appears in the list.
3. Assign that user a non-admin role and confirm the assignment persisted.
4. Change one harmless, reversible Settings field and confirm the success flash.
5. Log out and confirm the redirect to `/login`.

`two-factor.spec.ts`:

1. Turn two-factor authentication on from Profile → Two-Factor Authentication: confirm the password, then enter a real TOTP code computed from the setup key.
2. Log in again, confirm the login is challenged, and get through with one of the recovery codes.
3. Turn two-factor authentication off.

It runs on its own seeded account (`e2e-2fa@example.test`), so a run that fails with 2FA still on never blocks the smoke spec's login. Re-running the seeder (`php artisan db:seed --class='Database\Seeders\E2EAdminSeeder'` in the fixture app) turns it off again.

`passkeys.spec.ts`: add a passkey, sign in with it, delete it, and confirm it is refused afterwards.

`social-login.spec.ts`: confirm that signing in and linking leave for the provider with the right request, and that a callback with a wrong state is refused. The provider is never contacted.

`webhooks.spec.ts`: add an endpoint in Settings > Webhooks, send a test event to a receiver that runs inside the spec, check its signature with the secret the dialog showed, then an error answer, sending again, a user created in the panel (`user.created`) and deleting. It also checks the dialogs and the tab for accessibility problems.

`backups.spec.ts`: take a backup in Settings > Backups with the real `spatie/laravel-backup`, download it behind the password question, open the archive, and delete it.

`failed-jobs.spec.ts`: retry a failed job in Settings > Failed jobs, confirm that one the queue would lose cannot be retried, and delete the rest.

`generated-domain.spec.ts`: use the Products screens that the bootstrap script generates with `make:sk-domain`: create a record with two languages and two files, edit it, remove the files, then sort, search and export. It is skipped in upgrade mode (`SK_UPGRADE_FROM`).

`form-wizard.spec.ts`: use a multi-step form (`FB.wizard()`) that saves through those Product routes: a step with a server error holds the user back, checking a step saves nothing, and the last step saves the record. It is skipped in upgrade mode too.

`datatable-editing.spec.ts`: change a product's price in the table with the keyboard, confirm that a refused value is not kept and that the edited row moves in a table sorted by price. Then save a view of the Users table in the account, make it the default, and share it with a second user (`e2e-viewer@example.test`), who can use it but not change it. The price test is skipped in upgrade mode. The seeder deletes the saved views of both users.

This is a **smoke test, not coverage** — it exists to catch real-browser regressions (Inertia round-trips, redirects, session handling) that the jsdom-based `stubs/package.json` → `npm run test` (Vitest) suite structurally cannot see. It deliberately does not attempt per-page coverage, cross-browser runs (Firefox/WebKit), or visual regression — see `plan-docs/2026-09-06-playwright-e2e-smoke.md` for the scoping rationale.

## Running it locally

From the repo root:

```bash
E2E_BASE_URL="$(bash scripts/bootstrap-fixture-app.sh)" && export E2E_BASE_URL && npm run test:e2e
```

`scripts/bootstrap-fixture-app.sh` does the following, in order:

- creates a throwaway Laravel skeleton and requires this checkout into it as a Composer path repository;
- runs the package installer non-interactively, migrates a scratch SQLite database and seeds the E2E admin users;
- switches two-factor authentication on (fresh installs ship with it off) and the strict login limit off (the specs sign in with one account more than three times a minute);
- builds the frontend assets and starts a dev server and a queue worker. The webhook, backup and failed job specs need the worker, and private webhook addresses are allowed there.

It prints the fixture app's base URL, which `npm run test:e2e` (Playwright, `tests/e2e/`) reads via `E2E_BASE_URL`.

The backup spec needs the `sqlite3` and `unzip` command-line tools. The bootstrap script stops early when `sqlite3` is missing; it does not check for `unzip`.

The bootstrap script is safe to re-run against a fresh scratch directory; it does not touch this checkout beyond reading it as a path-repo source.

## Environment variables

| Variable | Used by | Default | Notes |
|---|---|---|---|
| `FIXTURE_DIR` | `scripts/bootstrap-fixture-app.sh` | a fresh temp directory | Where the throwaway Laravel skeleton is provisioned |
| `E2E_PORT` | `scripts/bootstrap-fixture-app.sh` | `8000` | Port the fixture app's dev server binds to |
| `E2E_BASE_URL` | `tests/e2e/playwright.config.ts` | printed by the bootstrap script | Base URL the Playwright spec navigates against |
| `E2E_ADMIN_EMAIL` | `scripts/e2e/fixtures/E2EAdminSeeder.php` | a fixed test-only address | Seeded admin login used by the "log in" step |
| `E2E_ADMIN_PASSWORD` | `scripts/e2e/fixtures/E2EAdminSeeder.php` | a fixed test-only string | Test-only credential for a disposable SQLite fixture — never a real credential against a real system. The two-factor spec's account uses it too |

## Why this lives in the package repo, not `stubs/`

Playwright, the bootstrap script, and the seeder are this package repository's own developer tooling for testing the kit's installed behavior — they are not a dependency a consumer app should ever install. That is why the new devDependency and `test:e2e` script were added to the **root** `package.json` only, and why `scripts/e2e/` and `tests/e2e/` sit outside `stubs/`, the tree that `sk:install`/`sk:update` copy into consumer apps (see `CLAUDE.md` § "The three code trees").

## CI

A dedicated `e2e` job in `.github/workflows/ci.yml` runs the bootstrap script and every spec on each PR, independently of (and in parallel with) the existing test jobs. On failure it uploads the Playwright test report as a build artifact for post-mortem review.
