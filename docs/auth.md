# Authentication

The starter kit combines Laravel Fortify for web authentication and Passport for API authentication.

## Web Authentication

Built-in flows include:

- login
- register
- forgot password
- reset password
- email verification
- confirm password
- two-factor challenge

These screens live under `resources/js/pages/Auth/`.

The confirm password form accepts 6 attempts per minute. Change it with `fortify.limiters.confirm-password` in `config/fortify.php`; the default is `6,1,confirm-password`.

When bot protection is enabled from the settings panel, the login, register, and forgot-password forms render the shared `TurnstileWidget` and validate `cf_turnstile_response` server-side.

The provider is either Cloudflare Turnstile or Google reCAPTCHA v2 (checkbox), one active at a time, chosen in Settings -> Security -> Bot Protection and stored as `turnstile.provider`. Nothing else changed: the request field is still `cf_turnstile_response`, the middleware alias is still `turnstile`, the on/off switch and key pair are still `services.turnstile.*` / `TURNSTILE_*`, and the component is still `TurnstileWidget`.

Bot protection covers the web login, register and forgot-password forms only. The API `auth/login` and `auth/register` endpoints are never CAPTCHA-gated: the package middleware skips routes in the `api` middleware group (including a `turnstile` alias left on older copies of `routes/api/public-api.php`), and they are protected by rate limits instead (login 5/min per IP plus 3/min per email, register 5/min per IP). API routes registered outside the `api` group are not exempt.

- Changing the provider requires entering the new provider's site key and secret key. Env-only route: add `'provider' => 'recaptcha'` to the `turnstile` block of the app's own `config/services.php` (a stored setting wins over config).
- The CSP gains Google's reCAPTCHA origins only while reCAPTCHA is the active, enabled provider.
- Existing installs: run `sk:update` first. An app that rewrote its own `app/Rules/TurnstileRule.php` or `app/Actions/Fortify/ValidateTurnstile.php` so that it no longer goes through the package rule keeps verifying against Cloudflare and rejects every login after a switch; restore the shipped versions before choosing reCAPTCHA.

## Profile Security

Authenticated users also get profile security tools:

- profile info update
- password update
- two-factor settings
- passkeys and linked social accounts, when they are switched on
- recovery code display and regeneration behind password confirmation
- browser session management
- avatar upload and removal

These flows are mounted from the profile screen and related routes in `routes/web/profile-route.php`.

## Password Policy

The password policy is driven by the **Settings → Security → Password Policy** admin tab. Rules are stored as `auth.*` setting keys and applied at runtime by `PasswordValidationRules`.

| Setting key | What it enforces |
|---|---|
| `auth.password_min_length` | Minimum character count (default: `10`) |
| `auth.password_require_mixed_case` | Upper and lower case required |
| `auth.password_require_numbers` | At least one digit required |
| `auth.password_require_symbols` | At least one symbol required |

Every Fortify flow picks up the active rules automatically — registration, password reset, password confirmation, and profile password update. Admin user create/update flows also apply the same rules.

Existing users' passwords are not invalidated when the policy changes — only newly submitted passwords are measured against the current rules.

### Password expiry

Setting `auth.password_expiry_days` to a value greater than `0` enables the `EnsurePasswordNotExpired` middleware. Authenticated users whose `password_changed_at` timestamp is older than the configured number of days are redirected to a dedicated, guest-style password-expired screen (route `password.expired`) until they set a new password. Setting `0` (the default) disables expiry entirely.

`password_changed_at` is stamped automatically on every password write: registration, password reset, profile update, and admin user create/update. Existing users received a `now()` back-fill when the migration ran, so they start the expiry clock from the deployment date rather than being immediately expired.

## Runtime Rules

- inactive users cannot start a web session; the Fortify login pipeline blocks accounts whose status is not `active`
- login is rate-limited when `auth.login_throttle = '1'` (the default, strict limiter): per minute 10 attempts per IP, 5 per account and IP, and 3 per account. Setting it to `'0'` in Settings → Security swaps in the more generous `login-relaxed` limiter (30 per minute per IP) instead of removing the limit: no admin setting can leave web login unthrottled
- the API auth routes have their own fixed limits, unaffected by this setting: login allows 5 per minute per IP and 3 per account, register and the two-factor challenge 5 per minute
- the two-factor challenge on the web has its own limiter: 5 per minute per pending login
- the routes that send mail on request (registration, forgot password, resending the verification mail) share an hourly limit per IP: one fifth of the hourly send limit in Settings → Mail, at least 1 and at most 10. There is no such limit while no send limit is set, and registration counts only while email verification is on. The limiter is `mail-trigger` in your `app/Providers/FortifyServiceProvider.php`
- the two-factor challenge is **single-use** — any wrong code, empty submit, or invalid recovery code immediately invalidates the challenge id; the client must re-login to obtain a fresh one. A password change ends it too, on the web and in the API
- the forgot-password POST route receives Turnstile middleware dynamically when the route is matched
- **self-delete is blocked on the API.** `UserPolicy::delete` returns `false` when actor === target, so `DELETE /api/v1/users/{self}` returns 403 even for users holding `users.delete`. The only supported self-removal flow is the password-confirmed Fortify path in the Profile UI.

### Passkeys

Users can sign in with a fingerprint, face or security key instead of a password. The feature is **off by default**.

**Switching it on.** Run `php artisan migrate` (the `passkeys` table), then turn on **Sign in with a passkey** in Settings → Security (`auth.passkeys`). The switch is shown only while the user model implements `Laravel\Fortify\Contracts\PasskeyUser`; the shipped `User` does. Switching it off works at once. After switching it on, run `php artisan route:cache` again if you cache routes, and restart long-running workers such as Octane.

Users add and delete passkeys on their profile page, below two-factor authentication. Both ask for a recent password confirmation and are blocked during impersonation.

- **Who can sign in:** only accounts whose status is `active`. If your own provider calls `Passkeys::authorizeLoginUsing()`, it replaces this check and has to repeat it.
- **What is skipped:** a passkey sign-in asks for neither the 2FA code nor Turnstile/reCAPTCHA. Password expiry still applies.
- **Rate limit:** 10 requests per minute per IP, and per user when signed in. `auth.login_throttle` does not relax it.
- **When passkeys are deleted:** on "Forgot password?" reset, when someone else sets the user's password (Users screen or API), and when the user is deleted. They are kept when users change their own password, and on deactivation, where they stop working.
- **HTTPS:** browsers require HTTPS (`localhost` is the exception), and passkeys do not work on a site opened by IP address.
- **Domain:** passkeys are bound to the `APP_URL` host. `APP_URL` must match the address users open, and moving to a new domain invalidates every passkey.

### Social login

Users can sign in with a Google, GitHub or Microsoft account. Every provider is **off by default**.

**Switching it on.**

1. An installed app runs `composer require laravel/socialite` (a new one can pass `sk:install --modules=socialite`) and `php artisan migrate` (the `sk_social_accounts` table).
2. Open Settings → Security → **Social login** and switch the provider on. Its callback URL, client ID and secret fields appear.
3. Copy the callback URL: `https://your-app.test/auth/{provider}/callback`, where `{provider}` is `google`, `github` or `microsoft`.
4. Create the keys at the provider and register that callback URL:
   - **Google:** Google Cloud Console → APIs & Services → Credentials → Create credentials → OAuth client ID, type "Web application"; the URL goes under "Authorized redirect URIs".
   - **GitHub:** Settings → Developer settings → OAuth Apps → New OAuth App; the URL is the "Authorization callback URL".
   - **Microsoft:** Microsoft Entra admin center → App registrations → New registration; add the URL as a "Web" redirect URI and create a secret under "Certificates & secrets" (enter its value, not its ID).
5. Enter the client ID and secret and save. Keys are kept only in the settings store (the secret encrypted), not in `.env`.

For Microsoft, **tenant** sets who can sign in: `common` (the default), `organizations`, `consumers`, or your tenant ID or domain. It has to agree with the account types chosen in the app registration.

The callback URL follows the host the site is opened on. Register the address users actually open; each additional host needs its own registration at the provider.

- **Who can sign in:** someone whose provider account is linked to an account with status `active`.
- **Linking:** a signed-in user links and unlinks on the "Linked accounts" tab of the profile. Both ask for a recent password confirmation and are blocked during impersonation. One provider account belongs to one user, and a user links one account per provider.
- **New people:** with registration open, they are sent to the register form with name and email filled in, set a password, and the account is created already linked. The usual register rules apply, including email verification. With registration closed they cannot get in.
- **No matching by email:** an existing account is never linked because the addresses match. Sign in with the password, then link from the profile.
- **Second step:** 2FA is asked as on a password sign-in. Turnstile/reCAPTCHA is not asked on a social sign-in, and there is no "remember me". Password expiry still applies.
- **Rate limit:** 10 requests per minute per IP, and per user when signed in, on the sign-in, callback and link addresses.
- **When links are deleted:** on "Forgot password?" reset, when someone else sets the user's password (Users screen or API), and when the user is deleted. They are kept when users change their own password, and on deactivation, where they stop working.
- **Switching a provider off:** its sign-in and link addresses answer 404. Existing links are kept and can still be unlinked; the profile tab stays for a user who still has a link, even while no provider at all is enabled.
- **Audit:** linking and unlinking are written to the activity log. Links removed by the password and deletion rules are only counted in the application log.
- **`SESSION_SAME_SITE=strict` does not work:** the browser does not send the session cookie when it returns from the provider, so sign-in and linking fail. Keep the default `lax`.

### Cutting off an account that is already signed in

The login-time check above cannot reach a session that is *already open* — an admin who deactivates a user would otherwise wait for that user's cookie to expire. Two pieces close that window.

**`EnsureUserIsActive` middleware.** Registered by `StarterKitServiceProvider::boot()` as the `sk.active` alias and appended to the `web` and `api` groups, so an existing install picks it up on `composer update` without touching `bootstrap/app.php`. On every request it reads `status` on the authenticated model and terminates when the value is on the operator's deny-list:

- **API / JSON request** → `403` in the kit's documented `ApiResponse` envelope (built in the middleware, so the shape does not depend on `ApiExceptionHandler` being registered).
- **Web request** → the stateful guard is logged out, the session invalidated, the CSRF token regenerated, then a redirect to the named `login` route carrying the same `sk-auth.inactive` copy the login-time block uses.
- **Web request whose credential cannot be cut** (a token guard reached through the `web` group), or an app with no `login` route → a plain `403`. Redirecting would loop, because the next request arrives with the same credential attached.

**It is deliberately fail-open.** It ships into apps whose `users.status` column the kit does not control, and a mass lockout is far worse than one extra request served to an account disabled a second ago. The request passes through whenever: no listed guard has a user; a listed guard is not declared under `auth.guards` or throws while resolving; the model carries no `status` attribute; `status` is null, a bool, or anything that does not normalise to a string; or the normalised value is simply **not** on the deny-list — unknown strings included. The middleware never infers "not active, therefore blocked"; it can only block a status that was explicitly listed.

**`RevokeUserAccessAction`.** The middleware only acts on requests that pass through the `web`/`api` groups. When a user's normalised status *transitions into* a denied value, this action additionally revokes Passport access **and** refresh tokens, unredeemed authorization/device codes (which could otherwise still be exchanged for a fresh access token), and the user's database session rows. It fires on a real transition only — editing the name of a user who has been inactive for a year revokes nothing — and never throws into the caller, because the status write has already committed. A password change, a password reset and deleting the user revoke the same access; see [Signing out other sessions](#signing-out-other-sessions).

**Configuration** — `config/starter-kit.php`, `security` block:

| Key | Default | What it does |
|---|---|---|
| `security.enforce_active_status` | `true` | Kill switch. `false` short-circuits the middleware **and** the token revocation on a status change. A password change, a reset or a deletion still revokes access. |
| `security.active_status_denied` | `['inactive', 'banned']` | The only statuses that terminate a session. Limited on purpose to the two non-active values the shipped `userStatus` definition produces. |
| `security.active_status_guards` | `['web', 'api']` | Guards inspected on each request. |
| `security.csp_extra_origins` | `[]` | Extra origins allowed for images, media and connections in the kit's Content-Security-Policy header. Write full origins (`https://cdn.example.com`, `wss://…`). Your storage disks and the Reverb socket are added for you. |
| `security.csp_nonce` | `false`; `sk:install` writes `STARTER_KIT_CSP_NONCE=true` to the `.env` of a new project | Inline scripts run only with the nonce of the current request, instead of `'unsafe-inline'`. Add `nonce="{{ Vite::cspNonce() }}"` to every inline `<script>` in your own Blade files, or the browser blocks it. Before turning it on in an older project, check that the theme script in your `resources/views/app.blade.php` has it too. The header is not sent in the `local` environment, so test it elsewhere. |

> `mergeConfigFrom` merges **top-level** keys only. A `config/starter-kit.php` published before this release has no `security` key at all and inherits the vendor block whole; a file carrying a *partial* `security` array replaces the vendor one for every nested key it omits. The middleware therefore falls back to class constants (`EnsureUserIsActive::ENFORCE_DEFAULT` / `::DENIED_DEFAULT` / `::GUARDS_DEFAULT`) that reproduce the shipped literals exactly, so both populations resolve the same values.

### Signing out other sessions

**`AuthenticateSession` in the `web` group.** `StarterKitServiceProvider` also appends Laravel's `AuthenticateSession` middleware to the `web` group, so an existing install picks it up on `composer update` without touching `bootstrap/app.php`. It stamps every signed-in browser session with a hash of the user's password and logs the session out on its next request once the two no longer match. A session with no stamp yet (one opened before the update) is stamped, not logged out. A `web` group that already lists the class or its `auth.session` alias is left as it is.

- **A password change or reset signs the user out everywhere else.** The profile password update, an admin changing the user's password and the forgot-password reset all change the hash, so every other browser and device is signed out, remember-me cookies included. When users change their own password, the browser they are using stays signed in.
- **"Log out other browser sessions" works on every session driver.** The profile action checks the password, re-hashes it through the session guard's `logoutOtherDevices()` and stores a new remember token, which also signs out sessions kept in `file`, `redis`, `memcached` and `cookie` stores. On the `database` driver the other session rows are deleted as well, so they leave the sessions list at once. The re-hash runs without model events: `password_changed_at` (the expiry clock) does not move and the activity log records no password change.
- `PurgeOtherSessionsAction` needs the default guard to be a session guard signed in as the same user; otherwise it throws a `LogicException` instead of reporting success.

## API Authentication

Passport powers the API side:

- personal access tokens
- `POST /api/v1/auth/register` and `POST /api/v1/auth/login` are public and throttled
- `POST /api/v1/auth/two-factor-challenge` is public and throttled
- `POST /api/v1/auth/logout` and `GET /api/v1/auth/me` require `auth:api`

### API Auth Flow

- `register` returns `201` with `{ user, token }` only when email verification is disabled
- when email verification is enabled, `register` returns `201` with `{ user, requires_verification: true }` and no token
- `login` can return `{ user, token }`, `{ requires_verification: true }`, or `{ requires_two_factor: true, challenge }`
- `two-factor-challenge` completes the API 2FA flow with either `code` or `recovery_code` and returns `{ user, token }` on success
- clients should branch on `requires_verification` and `requires_two_factor` instead of assuming every successful auth response contains a token

## Passport Configuration

Token lifetimes and the scope catalog are set under the `passport` key in `config/starter-kit.php` and applied by `StarterKitServiceProvider` at boot (a no-op when `laravel/passport` isn't installed).

| Config key (`passport.…`) | Env var | Default | Effect |
|---|---|---|---|
| `provider` | `STARTER_KIT_PASSPORT_PROVIDER` | `users` | Auth provider backing the auto-registered `api` guard. The guard is only synthesized when the app hasn't already defined `auth.guards.api` — a custom guard you defined yourself is never overridden. |
| `access_token_minutes` | `PASSPORT_TOKEN_MINUTES` | `60` | Access token TTL, applied via `Passport::tokensExpireIn()`. |
| `refresh_token_days` | `PASSPORT_REFRESH_TOKEN_DAYS` | `14` | Refresh token TTL, applied via `Passport::refreshTokensExpireIn()`. |
| `personal_token_days` | `PASSPORT_PERSONAL_TOKEN_DAYS` | `30` | Personal Access Token TTL, applied via `Passport::personalAccessTokensExpireIn()`. |
| `scopes` | — | 5 example scopes (`users.read`, `users.write`, `files.read`, `files.write`, `admin`) | Scope catalog registered with `Passport::tokensCan()`. It is also the allow-list `StoreApiTokenRequest` validates against when a PAT is created from `/admin/api-tokens` — requesting a scope outside this catalog is rejected with a validation error before it ever reaches Passport. The literal `*` is stripped from the allow-list even if present in the catalog, so a PAT can never be created with the wildcard scope from the UI. |
| `default_scopes` | — | `[]` (empty) | Scope(s) applied via `Passport::setDefaultScope()`. Only takes effect when `scopes` is non-empty. |
| `cookie_refresh` | `PASSPORT_COOKIE_REFRESH` | `false` | Serves `POST /oauth/token/refresh`, which gives a signed-in browser an API cookie. That cookie cannot be revoked: it works until it expires, even after a logout or password reset. Off, the route answers 404. |

Two legacy env vars still take precedence when set (non-null, non-empty string):

- `PASSPORT_TOKEN_DAYS` (days) overrides `access_token_minutes` — the value is multiplied by `24 * 60` to derive minutes.
- `PASSPORT_PERSONAL_TOKEN_MONTHS` (months) overrides `personal_token_days` — the value is multiplied by `30` to derive days.

Both map to the `passport.access_token_days` / `passport.personal_token_months` config keys, which are `null` by default; leave them unset to use the minutes/days keys above.

**Scope enforcement is opt-in.** Populating `passport.scopes` alone restricts nothing — it only registers the catalog and (optionally) the default. To actually gate a route, attach Passport's own `scope`/`scopes` middleware (e.g. `->middleware('scope:users.read')`). Leaving `scopes` empty preserves Passport's implicit `*` scope, so existing clients and tokens keep working unchanged. Note that OAuth2 clients created via `/admin/api-clients` don't carry scopes at all (removed — see [API Clients & Tokens](./api-clients.md)); the scope catalog above applies to Personal Access Tokens only.

## API Clients & Tokens

The admin panel provides a UI for managing Passport OAuth2 clients and Personal Access Tokens (PATs):

- `/admin/api-clients` — list, create, update, and delete OAuth2 clients
- `/admin/api-tokens` — manage Personal Access Tokens

Client secrets and PAT values are shown exactly once in a dismissal-blocked modal at creation time and are never stored in plaintext. See [API Clients & Tokens](./api-clients.md) for the full reference.

## Notes

- use Fortify for the browser-facing auth experience
- use Passport for external or token-based API consumers
- keep web and API auth concerns separate even when they share the same user model
