# Webhooks

When something happens in your application, such as a new user or a paid order, the kit sends a signed `POST` request to the addresses you choose. A failed request is tried again later. The format follows [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks).

## Turning it on

1. Run `php artisan migrate`. It creates `sk_webhook_endpoints` and `sk_webhook_deliveries`.
2. Run a [queue worker](#queue-worker).
3. Sign in as `system_admin` and open **Settings > Webhooks** (`?tab=webhooks`).
4. Add an endpoint: a name, an `https://` address and the events it should get.
5. Copy the signing secret. It starts with `whsec_` and is shown only once. Give it to the receiver.
6. Use **Send test**. It sends a `webhook.test` event with an empty `data` object, whether the endpoint subscribes to it or not.

Nothing is sent until you add an endpoint.

**New secret** replaces the secret. The old one stops working at once, also for deliveries that are still waiting. A disabled endpoint receives nothing, and its waiting deliveries fail. Deleting an endpoint also deletes its delivery history.

## Built-in events

| Event | Sent when | `data` |
| --- | --- | --- |
| `user.created` | The kit creates a user, or Laravel's `Registered` event fires | `id`, `first_name`, `last_name`, `email`, `status`, `roles` |
| `user.updated` | The name, email, status or roles of a user change | the same fields, plus `changed` |
| `user.deleted` | A user is deleted | the same fields as `user.created` |
| `role.created` | A role is created on the Roles screen | `id`, `name`, `display_name`, `permissions` |
| `role.updated` | A role is changed on the Roles screen | the same fields, plus `changed` |
| `role.deleted` | A role is deleted | `id`, `name`, `display_name` |

These events send **personal data**: the first name, last name and email of your users go to every endpoint that subscribes to a user event. Passwords, two-factor data and tokens are never sent.

Things to know:

- A user `id` is a UUID string. A role `id` is an integer.
- `changed` lists what changed. A role change appears there as `roles`.
- A role change alone is reported when the kit's user screens make it. Calling `assignRole()` in your own code sends nothing.
- Mass updates and deletes through the query builder fire no model events, so they send nothing.
- Users your code creates without `Registered` or the kit's `UserCreated` event send nothing.
- Deleting a user sends `user.deleted` once. Force deleting a user that is already in the trash sends nothing. Force deleting a live user sends it with `roles: []`.
- `display_name` holds one text per language, such as `{"en": "Author"}`.

## Your own events

Register an event in the `boot()` method of a service provider:

```php
use App\Events\OrderPaid;
use Lvntr\StarterKit\Facades\WebhookEvents;

public function boot(): void
{
    WebhookEvents::register(
        'order.paid',
        OrderPaid::class,
        fn (OrderPaid $event) => [
            'id' => $event->order->id,
            'total' => $event->order->total,
        ],
        'Order paid',
    );
}
```

The arguments are:

- **Key.** Sent as `type` and stored with each endpoint, so keep it stable. Lowercase letters, digits and underscores in parts joined by dots, 100 characters at most.
- **Event.** An event class, a string event such as `eloquent.deleted: App\Models\Order`, or a list of them.
- **Payload.** A closure that receives what a listener would receive. It returns the `data` array, `null` to skip the event, or another closure that builds the array after the database transaction commits.
- **Label** (optional). Plain text or a translation key, shown in the endpoint form.

Send only the fields you name. Do not return `$model->toArray()`.

Registering a key again replaces it, also for a built-in key. A delivery is stored only after the database transaction commits, so a rolled back transaction sends nothing. An error inside the payload closure is reported to your log and does not break the request that raised the event.

## The request

```http
POST /your/address HTTP/1.1
Content-Type: application/json
webhook-id: <delivery uuid>
webhook-timestamp: <unix seconds of this attempt>
webhook-signature: v1,<base64 signature>

{"type":"order.paid","timestamp":"2026-12-23T10:15:00Z","data":{"id":42,"total":"99.90"}}
```

- `webhook-id` stays the same for every attempt of one delivery.
- `webhook-timestamp` is the time of this attempt. It is part of the signature.
- `timestamp` in the body is the time of the event.

Answer with any 2xx status within 15 seconds. Do slow work after you answer, for example on your own queue.

## Verifying the signature

The signature is `v1,` followed by the base64 of an HMAC-SHA256 over `{webhook-id}.{webhook-timestamp}.{body}`. The key is the base64-decoded part of the secret after `whsec_`.

- Use the raw request body. A parsed and re-encoded body does not match.
- Compare in constant time.
- Reject a timestamp more than 5 minutes away from your clock.
- The header may hold several signatures separated by spaces. One match is enough.

You can use an official Standard Webhooks library instead: `standard-webhooks/standard-webhooks` for PHP (Composer) or `standardwebhooks` for Node (npm). Pass it the whole secret.

### PHP

```php
function verifyWebhook(string $secret, string $id, string $timestamp, string $signatures, string $body): bool
{
    if ($id === '' || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
        return false;
    }

    $key = base64_decode(substr($secret, strlen('whsec_')), true);

    if ($key === false || $key === '') {
        return false;
    }

    $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));

    foreach (explode(' ', $signatures) as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }

    return false;
}
```

In a Laravel receiver, call it from a route in `routes/api.php`:

```php
$valid = verifyWebhook(
    (string) config('services.shop.webhook_secret'),
    (string) $request->header('webhook-id'),
    (string) $request->header('webhook-timestamp'),
    (string) $request->header('webhook-signature'),
    $request->getContent(),
);
```

### Node

```js
const { createHmac, timingSafeEqual } = require('node:crypto');

function verifyWebhook(secret, headers, rawBody) {
    const id = headers['webhook-id'];
    const timestamp = headers['webhook-timestamp'];
    const signatures = headers['webhook-signature'];

    if (!id || !/^\d+$/.test(timestamp ?? '') || !signatures) return false;
    if (Math.abs(Date.now() / 1000 - Number(timestamp)) > 300) return false;

    const key = Buffer.from(secret.slice('whsec_'.length), 'base64');
    if (key.length === 0) return false;

    const digest = createHmac('sha256', key).update(`${id}.${timestamp}.`).update(rawBody).digest('base64');
    const expected = Buffer.from(`v1,${digest}`);

    return signatures.split(' ').some((signature) => {
        const given = Buffer.from(signature);
        return given.length === expected.length && timingSafeEqual(given, expected);
    });
}
```

With Express, keep the body raw:

```js
app.post('/webhooks', express.raw({ type: 'application/json' }), (req, res) => {
    if (!verifyWebhook(process.env.WEBHOOK_SECRET, req.headers, req.body)) return res.sendStatus(401);

    const event = JSON.parse(req.body);
    res.sendStatus(204);
});
```

## Delivery and retries

A delivery is `pending`, `succeeded` or `failed`. Any 2xx answer is a success. Anything else is a failure, including a redirect, which is not followed. The panel shows the status code, the duration, the error and the first 1000 characters of the answer.

### Retry schedule

There are 6 attempts: the first one right away, then after 1 minute, 5 minutes, 30 minutes, 2 hours and 6 hours. Each wait is counted from the previous attempt.

- On the `sync` queue driver there is only one attempt, and the request runs inside the request that raised the event. The panel shows a warning.
- On SQS a single wait is capped just under 12 hours, which is SQS's own limit.
- A refused address (see [Address rules](#address-rules)) fails at once and is not retried. A host name that does not resolve is retried.

**Send again** restarts a finished delivery with the same `webhook-id` and the full schedule. A pending delivery can be sent by hand only when its attempt is 15 minutes overdue, which means its job was lost, for example because the queue was cleared.

### At least once, in no order

The same delivery can arrive more than once. A worker that dies right after sending sends it again. Store the `webhook-id` of what you processed and skip it when it comes back. This also means a receiver that does so ignores **Send again** for a delivery it has already processed.

Deliveries can arrive in any order. Use `timestamp` in the body if order matters to you.

## Queue worker

Deliveries are queued jobs. Run a worker:

```bash
php artisan queue:work
```

If you set a queue name, include it: `php artisan queue:work --queue=webhooks,default`.

The `retry_after` value of your queue connection (`config/queue.php`) must be longer than the job timeout, which is the HTTP timeout plus 15 seconds (30 seconds by default). Otherwise a request can be sent twice. Amazon SQS has no `retry_after`; there, set the queue's visibility timeout in AWS above the job timeout.

## Address rules

Because the address is typed in a panel, the kit protects your internal network:

- Only `https`.
- Private, local, reserved and multicast addresses are refused. The check runs again before every request, and the connection goes to the checked IP.
- An address with a user name or password is refused.
- Redirects are not followed, and proxy settings from the environment are not used.
- Write international host names in their `xn--` form.

If you must send to an internal system, set `allow_private_hosts`. It switches the address check off and also allows `http`. Everyone who can edit endpoints can then reach your internal network.

## Configuration

These keys live under `webhooks` in `config/starter-kit.php`:

| Key | Env variable | Default | Meaning |
| --- | --- | --- | --- |
| `backoff` | `STARTER_KIT_WEBHOOK_BACKOFF` | `60,300,1800,7200,21600` | Seconds before each retry. The number of entries is the number of retries. Empty means no retry. |
| `timeout` | `STARTER_KIT_WEBHOOK_TIMEOUT` | `15` | Seconds the endpoint has to answer |
| `retention_days` | `STARTER_KIT_WEBHOOK_RETENTION_DAYS` | `30` | Age at which `webhooks:purge` deletes a delivery, at least 1 |
| `queue` | `STARTER_KIT_WEBHOOK_QUEUE` | `null` | Queue for deliveries. `null` is the default queue. |
| `allow_private_hosts` | `STARTER_KIT_WEBHOOK_ALLOW_PRIVATE_HOSTS` | `false` | Allow private addresses and `http` |

## Stored data and access

- Deliveries keep the request body and the start of the answer, so they hold personal data. They are deleted after 30 days by [`webhooks:purge`](artisan-commands.md#webhookspurge), which runs daily, also when your `routes/console.php` does not schedule it. Your scheduler must be running.
- Signing secrets are stored encrypted with your [data encryption key](encryption.md).
- Only `system_admin` can see and manage webhooks, because whoever adds an endpoint can send data out of the application. There is no separate permission.
- Changes made in the panel are written to the audit log with the endpoint name, its events and the address up to the host only.
