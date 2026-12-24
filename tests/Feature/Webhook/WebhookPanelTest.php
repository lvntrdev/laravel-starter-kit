<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Outgoing webhooks — the endpoints of Settings > Webhooks
|--------------------------------------------------------------------------
|
| Real vendor routes, spatie's role middleware and the kit's exception handler.
| Nothing is sent: DNS answers come from WhpGuard, and a stray request fails.
|
*/

use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Configuration\Exceptions as ExceptionConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Domain\Webhook\Jobs\DeliverWebhookJob;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookUrlGuard;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Facades\WebhookEvents;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Models\Role;
use Spatie\QueryBuilder\QueryBuilderRequest;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

const WHP_URL = 'https://hooks.example.test/in?token=sentinel-query';

const WHP_ROW = ['id', 'name', 'url', 'events', 'is_active', 'created_at'];

const WHP_DELIVERY = [
    'id', 'uuid', 'endpoint_id', 'endpoint_name', 'event', 'status', 'attempts', 'response_status', 'duration_ms',
    'error', 'last_attempt_at', 'next_attempt_at', 'created_at', 'can_retry',
];

class WhpGuard extends WebhookUrlGuard
{
    /** @var list<string> */
    public array $ips = ['93.184.216.34'];

    protected function lookup(string $host): array
    {
        return $this->ips;
    }
}

function whpUser(string $role): User
{
    $user = User::withoutEvents(fn (): User => User::query()->create([
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => "{$role}@webhook.test", 'password' => 'x', 'status' => 'active',
    ]));
    $user->forceFill(['email_verified_at' => now()])->saveQuietly();
    Role::findOrCreate($role, 'web');

    return $user->assignRole($role)->refresh();
}

/** @param  array<string, mixed>  $attributes */
function whpEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create([
        'name' => 'Receiver', 'url' => WHP_URL, 'secret' => WebhookEndpoint::newSecret(), 'events' => ['user.created'], ...$attributes,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function whpDelivery(?WebhookEndpoint $endpoint = null, array $attributes = []): WebhookDelivery
{
    return ($endpoint ?? whpEndpoint())->deliveries()->create([
        'event' => 'user.created', 'payload' => '{"sentinel":"payload"}', 'response_excerpt' => 'sentinel-excerpt', ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function whpPayload(array $overrides = []): array
{
    return [...['name' => 'Orders', 'url' => WHP_URL, 'events' => ['user.created', 'role.deleted'], 'is_active' => true], ...$overrides];
}

/** @return list<array{event: string, description: string, properties: array<string, mixed>}> */
function whpAudit(): array
{
    return DB::table('activity_log')->where('log_name', 'audit')->orderBy('id')->get()
        ->map(fn (object $row): array => [
            'event' => $row->event,
            'description' => $row->description,
            'properties' => json_decode($row->properties, true),
        ])->all();
}

beforeEach(function (): void {
    (require dirname(__DIR__, 3).'/database/migrations/2026_12_23_100000_create_sk_webhook_tables.php')->up();

    DB::statement('PRAGMA foreign_keys = ON');

    // Spatie's own provider is not loaded here.
    app()->bind(QueryBuilderRequest::class, fn (): QueryBuilderRequest => QueryBuilderRequest::fromRequest(request()));

    // Both come from Bootstrap in a consumer app.
    app('router')->aliasMiddleware('role', RoleMiddleware::class);
    ApiExceptionHandler::register(new ExceptionConfiguration(app(ExceptionHandler::class)));

    $this->guard = new WhpGuard;
    app()->instance(WebhookUrlGuard::class, $this->guard);
    Http::preventStrayRequests();
    Queue::fake([DeliverWebhookJob::class]);

    $this->admin = whpUser('system_admin');
    $this->actingAs($this->admin);
});

it('lets nobody but system_admin in', function (string $method, string $path): void {
    $endpoint = whpEndpoint();
    $delivery = whpDelivery($endpoint, ['status' => WebhookDelivery::STATUS_FAILED]);
    $uri = '/settings/webhooks'.strtr($path, ['{endpoint}' => $endpoint->id, '{delivery}' => $delivery->id]);
    $before = [WebhookEndpoint::query()->toBase()->get()->all(), WebhookDelivery::query()->toBase()->get()->all()];

    $this->actingAs(whpUser('admin'));
    $this->json($method, $uri, whpPayload())->assertForbidden();

    // The controller holds on its own when an override stub drops the role from the route.
    app('router')->aliasMiddleware('role', PassThroughForWebhookPanel::class);
    $this->json($method, $uri, whpPayload())->assertForbidden();

    auth()->logout();
    $this->json($method, $uri, whpPayload())->assertUnauthorized();

    expect([WebhookEndpoint::query()->toBase()->get()->all(), WebhookDelivery::query()->toBase()->get()->all()])->toEqual($before);
    Queue::assertNothingPushed();
})->with([
    ['GET', '/dt'],
    ['GET', '/form'],
    ['GET', '/form/{endpoint}'],
    ['POST', ''],
    ['PUT', '/{endpoint}'],
    ['DELETE', '/{endpoint}'],
    ['POST', '/{endpoint}/secret'],
    ['POST', '/{endpoint}/test'],
    ['GET', '/deliveries/dt'],
    ['GET', '/deliveries/{delivery}'],
    ['POST', '/deliveries/{delivery}/retry'],
]);

class PassThroughForWebhookPanel
{
    public function handle(mixed $request, Closure $next): mixed
    {
        return $next($request);
    }
}

it('shows the secret when an endpoint is added and when it is renewed, and never again', function (): void {
    $added = $this->postJson('/settings/webhooks', whpPayload())->assertCreated();
    $endpoint = WebhookEndpoint::query()->sole();
    $first = $endpoint->secret;

    expect($added->json('data'))->toBe(['secret' => $first])
        ->and($added->headers->get('Cache-Control'))->toContain('no-store')
        ->and($endpoint->only('name', 'url', 'events', 'is_active'))->toBe(whpPayload())
        ->and($first)->toStartWith('whsec_');

    $renewed = $this->postJson("/settings/webhooks/{$endpoint->id}/secret")->assertOk();
    $second = $endpoint->refresh()->secret;

    expect($renewed->json('data'))->toBe(['secret' => $second])
        ->and($renewed->headers->get('Cache-Control'))->toContain('no-store')
        ->and($second)->not->toBe($first);

    $cipher = DB::table('sk_webhook_endpoints')->value('secret');
    $delivery = whpDelivery($endpoint);
    $answers = [
        $this->getJson('/settings/webhooks/dt'),
        $this->getJson("/settings/webhooks/form/{$endpoint->id}"),
        $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload(['name' => 'Renamed'])),
        $this->postJson("/settings/webhooks/{$endpoint->id}/test"),
        $this->getJson('/settings/webhooks/deliveries/dt'),
        $this->getJson("/settings/webhooks/deliveries/{$delivery->id}"),
        $this->deleteJson("/settings/webhooks/{$endpoint->id}"),
    ];

    foreach ($answers as $answer) {
        expect($answer->assertOk()->getContent())->not->toContain('whsec_')->not->toContain('"secret"')->not->toContain($cipher);
    }

    expect(WebhookEndpoint::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

it('does not use up the limit of other routes or of the password confirmation', function (): void {
    // A throttle without a prefix counts on one key per user, whatever the route.
    Route::post('plain', fn (): string => 'ok')->middleware(['web', 'auth', 'throttle:6,1']);
    $test = '/settings/webhooks/'.whpEndpoint()->id.'/test';

    foreach (range(1, 6) as $ignored) {
        $this->postJson($test)->assertSuccessful();
    }

    foreach (range(1, 6) as $ignored) {
        $this->post('plain')->assertOk();
    }

    $this->post('plain')->assertTooManyRequests();
    $this->postJson('/user/confirm-password', ['password' => 'wrong'])->assertUnprocessable();
});

it('lists the endpoints with their full URL', function (): void {
    $endpoint = whpEndpoint();

    $rows = $this->getJson('/settings/webhooks/dt')->assertOk()->json('data.data');

    expect($rows)->toHaveCount(1)
        ->and(array_keys($rows[0]))->toBe(WHP_ROW)
        ->and($rows[0])->toMatchArray(['id' => $endpoint->id, 'url' => WHP_URL, 'events' => ['user.created'], 'is_active' => true])
        ->and($rows[0]['created_at'])->toBe(to_api_date($endpoint->created_at));
});

it('gives the form an endpoint, the events and the state of the queue', function (): void {
    WebhookEvents::register('order.paid', 'whp.order-paid', fn (): array => []);
    config()->set('queue.default', 'redis');

    $new = $this->getJson('/settings/webhooks/form')->assertOk()->json('data');
    $edit = $this->getJson('/settings/webhooks/form/'.whpEndpoint(['events' => ['user.created', 'gone.event']])->id)->assertOk()->json('data');

    expect($new)->toBe(['endpoint' => null, 'events' => WebhookEvents::all(), 'queue_is_sync' => false])
        ->and($new['events'])->toContain(['key' => 'order.paid', 'label' => 'Order Paid'])
        ->and(array_keys($edit['endpoint']))->toBe(WHP_ROW)
        // Not registered any more, but still stored: the form has to be able to show and remove it.
        ->and($edit['events'])->toBe([...WebhookEvents::all(), ['key' => 'gone.event', 'label' => 'gone.event']]);
});

it('knows the connection the job really uses', function (string $default, ?string $routed, bool $sync): void {
    config()->set('queue.default', $default);
    config()->set('queue.connections.inline', ['driver' => 'sync']);

    if ($routed !== null) {
        app('queue')->route(DeliverWebhookJob::class, connection: $routed);
    }

    expect($this->getJson('/settings/webhooks/form')->json('data.queue_is_sync'))->toBe($sync);
})->with([
    'default' => ['redis', null, false],
    'default sync' => ['sync', null, true],
    'renamed sync connection' => ['inline', null, true],
    'routed away from sync' => ['sync', 'redis', false],
    'routed to sync' => ['redis', 'sync', true],
]);

it('validates an endpoint', function (array $overrides, string $field): void {
    $this->postJson('/settings/webhooks', whpPayload($overrides))->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(WebhookEndpoint::query()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'long name' => [['name' => str_repeat('a', 101)], 'name'],
    'no url' => [['url' => null], 'url'],
    'url as a list' => [['url' => ['https://hooks.example.test']], 'url'],
    'long url' => [['url' => 'https://hooks.example.test/'.str_repeat('a', 2022)], 'url'],
    'http' => [['url' => 'http://hooks.example.test'], 'url'],
    'internal address' => [['url' => 'https://127.0.0.1/in'], 'url'],
    'no events' => [['events' => []], 'events'],
    'events as text' => [['events' => 'user.created'], 'events'],
    'events with keys' => [['events' => ['a' => 'user.created']], 'events'],
    'nested events' => [['events' => [['user.created']]], 'events'],
    'unknown event' => [['events' => ['user.created', 'gone.event']], 'events'],
    'the test event' => [['events' => ['webhook.test']], 'events'],
    'no state' => [['is_active' => null], 'is_active'],
    'state as text' => [['is_active' => 'maybe'], 'is_active'],
]);

it('says why an address is refused, also when it does not resolve', function (): void {
    $this->guard->ips = ['10.0.0.5'];
    $this->postJson('/settings/webhooks', whpPayload())->assertUnprocessable()
        ->assertJsonPath('errors.url.0', __('sk-webhooks.errors.host_private', ['host' => 'hooks.example.test']));

    $this->guard->ips = [];
    $this->postJson('/settings/webhooks', whpPayload())->assertUnprocessable()
        ->assertJsonPath('errors.url.0', __('sk-webhooks.errors.host_not_found', ['host' => 'hooks.example.test']));
});

it('saves the other fields while the unchanged address does not resolve', function (): void {
    $endpoint = whpEndpoint();
    $secret = $endpoint->secret;
    $this->guard->ips = [];

    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload(['name' => 'Renamed', 'is_active' => false]))->assertOk();
    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload(['url' => 'https://other.example.test']))
        ->assertUnprocessable()->assertJsonValidationErrors('url');

    expect($endpoint->refresh()->only('name', 'url', 'events', 'is_active', 'secret'))->toBe([
        ...whpPayload(['name' => 'Renamed', 'is_active' => false]), 'secret' => $secret,
    ]);
});

it('closes the waiting deliveries of an endpoint that is disabled', function (): void {
    $endpoint = whpEndpoint();
    $waiting = whpDelivery($endpoint, ['attempts' => 2, 'error' => 'old', 'next_attempt_at' => now()->addHour()]);
    $new = whpDelivery($endpoint);
    $sent = whpDelivery($endpoint, ['status' => WebhookDelivery::STATUS_SUCCEEDED]);
    $other = whpDelivery();

    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload(['is_active' => false]))->assertOk();
    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload())->assertOk();

    expect($waiting->refresh()->only('status', 'error', 'next_attempt_at'))
        ->toBe(['status' => 'failed', 'error' => __('sk-webhooks.errors.endpoint_disabled'), 'next_attempt_at' => null])
        ->and($new->refresh()->status)->toBe(WebhookDelivery::STATUS_FAILED)
        ->and($sent->refresh()->status)->toBe(WebhookDelivery::STATUS_SUCCEEDED)
        ->and($other->refresh()->status)->toBe(WebhookDelivery::STATUS_PENDING);
});

it('keeps a stored event that is no longer registered, but takes no other unknown one', function (): void {
    $endpoint = whpEndpoint(['events' => ['gone.event']]);

    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload(['events' => ['gone.event', 'user.created', 'user.created']]))->assertOk();
    expect($endpoint->refresh()->events)->toBe(['gone.event', 'user.created']);

    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload(['events' => ['lost.event']]))->assertJsonValidationErrors('events');
});

it('sends a test to one endpoint only, subscribed or not', function (): void {
    whpEndpoint(['name' => 'Bystander']);
    $endpoint = whpEndpoint(['events' => ['user.created']]);
    $this->travelTo('2026-12-23 10:00:00');

    $answer = $this->postJson("/settings/webhooks/{$endpoint->id}/test")->assertOk()->json('data');
    $delivery = WebhookDelivery::query()->sole();

    expect($delivery->endpoint_id)->toBe($endpoint->id)
        ->and($delivery->event)->toBe('webhook.test')
        ->and($delivery->payload)->toBe('{"type":"webhook.test","timestamp":"2026-12-23T10:00:00Z","data":{}}')
        ->and($answer)->toMatchArray(['id' => $delivery->id, 'status' => 'pending', 'can_retry' => false]);
    Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job): bool => $job->deliveryId === $delivery->id);
});

it('sends no test to a disabled endpoint', function (): void {
    $endpoint = whpEndpoint(['is_active' => false]);

    $this->postJson("/settings/webhooks/{$endpoint->id}/test")->assertUnprocessable()
        ->assertJsonPath('message', __('sk-webhooks.errors.endpoint_disabled'));

    expect(WebhookDelivery::query()->count())->toBe(0);
});

it('lists deliveries newest first without their content, and filters them', function (): void {
    $first = whpEndpoint();
    $second = whpEndpoint(['name' => 'Second']);
    $a = whpDelivery($first);
    $b = whpDelivery($second, ['event' => 'role.deleted', 'status' => WebhookDelivery::STATUS_FAILED, 'error' => 'HTTP 500', 'response_status' => 500]);
    $c = whpDelivery($second);

    $list = fn (string $query = ''): array => $this->getJson('/settings/webhooks/deliveries/dt'.$query)->assertOk()->json('data.data');
    $all = $this->getJson('/settings/webhooks/deliveries/dt')->assertOk();

    expect(array_column($all->json('data.data'), 'id'))->toBe([$c->id, $b->id, $a->id])
        ->and(array_keys($all->json('data.data.1')))->toBe(WHP_DELIVERY)
        ->and($all->json('data.data.1'))->toMatchArray([
            'uuid' => $b->uuid, 'endpoint_id' => $second->id, 'endpoint_name' => 'Second', 'status' => 'failed',
            'response_status' => 500, 'error' => 'HTTP 500', 'can_retry' => true, 'last_attempt_at' => null,
        ])
        ->and($all->json('data.data.0.can_retry'))->toBeFalse()
        ->and($all->getContent())->not->toContain('sentinel')
        ->and(array_column($list("?filter[endpoint_id]={$second->id}"), 'id'))->toBe([$c->id, $b->id])
        ->and(array_column($list('?filter[event]=role.deleted'), 'id'))->toBe([$b->id])
        ->and(array_column($list("?filter[status]=pending&filter[endpoint_id]={$second->id}"), 'id'))->toBe([$c->id]);

    // A waiting row whose job was lost can be sent again.
    $this->travel(16)->minutes();
    expect($list()[0]['can_retry'])->toBeTrue();
});

it('shows one delivery with its content', function (): void {
    $delivery = whpDelivery();

    $data = $this->getJson("/settings/webhooks/deliveries/{$delivery->id}")->assertOk()->json('data');

    expect(array_keys($data))->toBe([...WHP_DELIVERY, 'payload', 'response_excerpt'])
        ->and($data['payload'])->toBe('{"sentinel":"payload"}')
        ->and($data['response_excerpt'])->toBe('sentinel-excerpt');

    $delivery->update(['response_excerpt' => null]);
    expect($this->getJson("/settings/webhooks/deliveries/{$delivery->id}")->json('data'))->toHaveKey('response_excerpt', null);
});

it('sends a finished delivery again, but not one that is waiting', function (): void {
    $delivery = whpDelivery(attributes: ['status' => WebhookDelivery::STATUS_FAILED, 'attempts' => 6, 'error' => 'old']);

    $this->postJson("/settings/webhooks/deliveries/{$delivery->id}/retry")->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.attempts', 0)
        ->assertJsonPath('data.error', null);
    Queue::assertPushedTimes(DeliverWebhookJob::class, 1);

    $this->postJson("/settings/webhooks/deliveries/{$delivery->id}/retry")->assertUnprocessable()
        ->assertJsonPath('message', __('sk-webhooks.errors.already_pending'));
    Queue::assertPushedTimes(DeliverWebhookJob::class, 1);
    expect(whpAudit())->toHaveCount(1);
});

it('answers 404 in the envelope for what does not exist', function (string $method, string $path): void {
    $this->json($method, "/settings/webhooks{$path}", whpPayload())->assertNotFound()->assertJsonPath('success', false)->assertJsonPath('status', 404);
})->with([
    ['GET', '/form/999'], ['PUT', '/999'], ['DELETE', '/999'], ['POST', '/999/secret'], ['POST', '/999/test'],
    ['GET', '/deliveries/999'], ['POST', '/deliveries/999/retry'], ['GET', '/deliveries/abc'],
]);

it('audits what an admin does, with the host as the only part of the URL', function (): void {
    $added = $this->postJson('/settings/webhooks', whpPayload())->json('data.secret');
    $endpoint = WebhookEndpoint::query()->sole();
    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload())->assertOk();
    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload(['name' => 'Renamed', 'events' => ['user.created'], 'url' => 'https://other.example.test:8443/sentinel-path#sentinel-fragment?x']))->assertOk();
    $renewed = $this->postJson("/settings/webhooks/{$endpoint->id}/secret")->json('data.secret');
    $delivery = whpDelivery($endpoint, ['status' => WebhookDelivery::STATUS_SUCCEEDED]);
    $this->postJson("/settings/webhooks/deliveries/{$delivery->id}/retry")->assertOk();
    $this->deleteJson("/settings/webhooks/{$endpoint->id}")->assertOk();

    $before = ['name' => 'Orders', 'url' => 'https://hooks.example.test', 'events' => ['user.created', 'role.deleted'], 'is_active' => true];
    $after = ['name' => 'Renamed', 'url' => 'https://other.example.test:8443', 'events' => ['user.created'], 'is_active' => true];

    // Saving without a change leaves no row.
    expect(whpAudit())->toBe([
        ['event' => 'created', 'description' => 'Webhook endpoint created', 'properties' => $before],
        ['event' => 'updated', 'description' => 'Webhook endpoint updated', 'properties' => $after],
        ['event' => 'updated', 'description' => 'Webhook secret renewed', 'properties' => $after],
        ['event' => 'updated', 'description' => 'Webhook delivery retried', 'properties' => [...$after, 'delivery' => $delivery->uuid, 'event' => 'user.created']],
        ['event' => 'deleted', 'description' => 'Webhook endpoint deleted', 'properties' => $after],
    ])->and(DB::table('activity_log')->pluck('causer_id')->unique()->all())->toBe([$this->admin->id])
        ->and(DB::table('activity_log')->pluck('subject_id')->unique()->all())->toEqual([$endpoint->id]);

    expect($added)->toStartWith('whsec_')->and($renewed)->toStartWith('whsec_')
        ->and(json_encode(DB::table('activity_log')->get(), JSON_UNESCAPED_SLASHES))
        ->not->toContain('whsec_')->not->toContain('sentinel')->not->toContain('"secret"');
});

it('changes no endpoint when the change cannot be audited', function (): void {
    $endpoint = whpEndpoint();
    $before = DB::table('sk_webhook_endpoints')->get()->all();
    DB::statement('drop table activity_log');

    $this->postJson("/settings/webhooks/{$endpoint->id}/secret")->assertServerError();
    $this->postJson('/settings/webhooks', whpPayload())->assertServerError();
    $this->putJson("/settings/webhooks/{$endpoint->id}", whpPayload())->assertServerError();
    $this->deleteJson("/settings/webhooks/{$endpoint->id}")->assertServerError();

    expect(DB::table('sk_webhook_endpoints')->get()->all())->toEqual($before);
});

it('does not send again when the retry cannot be audited', function (): void {
    $delivery = whpDelivery(attributes: ['status' => WebhookDelivery::STATUS_FAILED, 'error' => 'old']);
    DB::statement('drop table activity_log');

    $this->postJson("/settings/webhooks/deliveries/{$delivery->id}/retry")->assertServerError();

    expect($delivery->refresh()->only('status', 'error', 'run'))->toBe(['status' => 'failed', 'error' => 'old', 'run' => 0]);
    Queue::assertNothingPushed();
});
