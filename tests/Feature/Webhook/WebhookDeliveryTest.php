<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Outgoing webhooks — signature, sending and retries
|--------------------------------------------------------------------------
|
| Jobs run through Laravel's own worker on the `database` queue, so attempts,
| delays and releases are the real ones. DNS answers come from $whdDns.
|
*/

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Domain\Webhook\Actions\RetryDeliveryAction;
use Lvntr\StarterKit\Domain\Webhook\Actions\UpdateWebhookEndpointAction;
use Lvntr\StarterKit\Domain\Webhook\DTOs\WebhookEndpointDTO;
use Lvntr\StarterKit\Domain\Webhook\Jobs\DeliverWebhookJob;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookDispatcher;
use Lvntr\StarterKit\Domain\Webhook\WebhookSignature;
use Lvntr\StarterKit\Domain\Webhook\WebhookUrlGuard;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Tests\TestCase;

uses(TestCase::class);

const WHD_BODY = '{"type":"order.paid","timestamp":"2026-12-23T10:00:00Z","data":{"url":"https://x.test/ü","total":10.0}}';

class WhdGuard extends WebhookUrlGuard
{
    /** @var list<string> */
    public array $ips = ['93.184.216.34', '2606:4700::1111'];

    protected function lookup(string $host): array
    {
        return $this->ips;
    }
}

function whdDelivery(string $url = 'https://hooks.example.test/in?token=sentinel-query'): WebhookDelivery
{
    $endpoint = WebhookEndpoint::query()->create([
        'name' => 'Receiver', 'url' => $url, 'secret' => WebhookEndpoint::newSecret(), 'events' => ['order.paid'],
    ]);

    return $endpoint->deliveries()->create(['event' => 'order.paid', 'payload' => WHD_BODY])->refresh();
}

function whdSend(WebhookDelivery $delivery): WebhookDelivery
{
    app(WebhookDispatcher::class)->dispatch($delivery);
    whdWork();

    return $delivery->refresh();
}

/** Runs every job that is due now. */
function whdWork(): void
{
    while (DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->whereNull('reserved_at')->exists()) {
        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
    }
}

/** An answer to every request; the options of the last one end up in $options. */
function whdAnswer(int $status, string $body = '', ?array &$options = null): void
{
    Http::fake(function (Request $request, array $used) use ($status, $body, &$options) {
        $options = $used;

        return Http::response($body, $status);
    });
}

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);

    (require dirname(__DIR__, 3).'/database/migrations/2026_12_23_100000_create_sk_webhook_tables.php')->up();
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    $this->guard = new WhdGuard;
    app()->instance(WebhookUrlGuard::class, $this->guard);
    Http::preventStrayRequests();
    $this->travelTo('2026-12-23 10:00:00');
});

it('signs like the reference library of Standard Webhooks', function (): void {
    // testSignFunctionWorks in libraries/php/tests/WebhookTest.php of standard-webhooks/standard-webhooks.
    $signature = WebhookSignature::sign('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}');

    expect($signature)->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=');
});

it('refuses to sign with an unusable secret', function (string $secret): void {
    WebhookSignature::sign($secret, 'id', 1, '{}');
})->with(['whsec_', '', 'whsec_%%%'])->throws(InvalidArgumentException::class);

it('posts the stored body with a signature over it', function (): void {
    whdAnswer(204);
    $delivery = whdDelivery();

    whdSend($delivery);

    Http::assertSentCount(1);
    [$request] = Http::recorded()->first();
    $key = base64_decode(substr($delivery->endpoint->secret, 6));
    $timestamp = (string) now()->getTimestamp();

    expect($request->method())->toBe('POST')
        ->and($request->url())->toBe('https://hooks.example.test/in?token=sentinel-query')
        ->and($request->body())->toBe(WHD_BODY)
        ->and($request->header('Content-Type'))->toBe(['application/json'])
        ->and($request->header('webhook-id'))->toBe([$delivery->uuid])
        ->and($request->header('webhook-timestamp'))->toBe([$timestamp])
        ->and($request->header('webhook-signature'))->toBe(['v1,'.base64_encode(hash_hmac('sha256', "{$delivery->uuid}.{$timestamp}.".WHD_BODY, $key, true))])
        ->and($delivery->status)->toBe(WebhookDelivery::STATUS_SUCCEEDED)
        ->and($delivery->only('attempts', 'response_status', 'response_excerpt', 'error', 'next_attempt_at'))
        ->toBe(['attempts' => 1, 'response_status' => 204, 'response_excerpt' => null, 'error' => null, 'next_attempt_at' => null])
        ->and($delivery->duration_ms)->toBeInt()
        ->and($delivery->last_attempt_at->toDateTimeString())->toBe('2026-12-23 10:00:00')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('connects to the checked addresses, without a proxy or a redirect', function (string $url, array $curl): void {
    whdAnswer(200, options: $options);

    whdSend(whdDelivery($url));

    expect($options['curl'])->toBe($curl)
        ->and($options['proxy'])->toBe('')
        ->and($options['allow_redirects'])->toBeFalse()
        ->and($options['connect_timeout'])->toBe(5)
        ->and($options['timeout'])->toBe(15)
        ->and($options)->not->toHaveKey('stream');
})->with([
    'name' => ['https://Hooks.example.test/in', [CURLOPT_RESOLVE => ['hooks.example.test:443:93.184.216.34,[2606:4700::1111]']]],
    'port' => ['https://hooks.example.test:8443/in', [CURLOPT_RESOLVE => ['hooks.example.test:8443:93.184.216.34,[2606:4700::1111]']]],
    // Nothing is looked up for these, and an entry would only override the checked address.
    'IPv4' => ['https://93.184.216.34/in', []],
    'IPv6' => ['https://[2606:4700::1111]/in', []],
]);

it('really pins the connection, past a proxy from the environment', function (): void {
    // The one test without a fake: a listener on the loopback interface.
    config()->set('starter-kit.webhooks.allow_private_hosts', true);
    $this->guard->ips = ['127.0.0.1'];
    Http::allowStrayRequests();
    $server = proc_open([PHP_BINARY, '-r', <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $client = stream_socket_accept($server, 10);
        $request = fread($client, 65536);
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 300000\r\nConnection: close\r\n\r\n".str_repeat('a', 300000));
        fclose($client);
        echo strtok($request, "\r\n"), "\n";
        PHP], [1 => ['pipe', 'w']], $pipes);
    $port = (int) substr(strrchr(trim((string) fgets($pipes[1])), ':'), 1);
    putenv('http_proxy=http://127.0.0.1:1');

    try {
        $delivery = whdSend(whdDelivery("http://hooks.invalid:{$port}/in"));
    } finally {
        putenv('http_proxy');
    }

    expect($delivery->error)->toBeNull()
        ->and($delivery->status)->toBe(WebhookDelivery::STATUS_SUCCEEDED)
        ->and($delivery->response_excerpt)->toBe(str_repeat('a', 1000))
        ->and(trim((string) fgets($pipes[1])))->toBe('POST /in HTTP/1.1');
    proc_close($server);
});

it('keeps the first thousand characters of the answer', function (string $body, string $excerpt): void {
    whdAnswer(200, $body);

    expect(whdSend(whdDelivery())->response_excerpt)->toBe($excerpt);
})->with([
    'four-byte characters' => [str_repeat('😀', 5000), str_repeat('😀', 1000)],
    'not UTF-8' => ["ok \xB1\x31", 'ok ?1'],
    'short' => ['0', '0'],
]);

it('retries on the schedule and fails after the last attempt', function (): void {
    whdAnswer(500, 'broken');
    $delivery = whdDelivery();
    app(WebhookDispatcher::class)->dispatch($delivery);

    foreach ([60, 300, 1800, 7200, 21600] as $index => $delay) {
        whdWork();
        $delivery->refresh();

        expect($delivery->status)->toBe(WebhookDelivery::STATUS_PENDING)
            ->and($delivery->attempts)->toBe($index + 1)
            ->and($delivery->response_status)->toBe(500)
            ->and($delivery->response_excerpt)->toBe('broken')
            ->and($delivery->error)->toBe(__('sk-webhooks.errors.http_status', ['status' => 500]))
            ->and($delivery->next_attempt_at->getTimestamp())->toBe(now()->getTimestamp() + $delay);

        $this->travel($delay - 1)->seconds();
        whdWork();
        Http::assertSentCount($index + 1);
        $this->travel(1)->seconds();
    }

    whdWork();
    $delivery->refresh();

    expect($delivery->status)->toBe(WebhookDelivery::STATUS_FAILED)
        ->and($delivery->attempts)->toBe(6)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);

    $headers = Http::recorded()->map(fn (array $pair): array => $pair[0]->headers());
    expect($headers)->toHaveCount(6)
        ->and($headers->pluck('webhook-id.0')->unique()->all())->toBe([$delivery->uuid])
        ->and($headers->pluck('webhook-timestamp.0')->unique())->toHaveCount(6)
        ->and($headers->pluck('webhook-signature.0')->unique())->toHaveCount(6);
});

it('stops retrying once the endpoint accepts', function (): void {
    Http::fakeSequence()->push('', 503)->push('', 200);
    $delivery = whdSend(whdDelivery());

    $this->travel(60)->seconds();
    whdWork();

    expect($delivery->refresh()->only('status', 'attempts', 'response_status', 'error'))
        ->toBe(['status' => 'succeeded', 'attempts' => 2, 'response_status' => 200, 'error' => null])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('does not follow a redirect', function (): void {
    Http::fake(['hooks.example.test/*' => Http::response('', 302, ['Location' => 'https://10.0.0.5/admin']), '*' => Http::response('internal')]);

    $delivery = whdSend(whdDelivery());

    Http::assertSentCount(1);
    expect($delivery->response_status)->toBe(302)->and($delivery->status)->toBe(WebhookDelivery::STATUS_PENDING);
});

it('checks the address again before every attempt', function (): void {
    whdAnswer(500);
    $delivery = whdSend(whdDelivery());

    $this->guard->ips = ['93.184.216.34', '169.254.169.254'];
    $this->travel(60)->seconds();
    whdWork();

    Http::assertSentCount(1);
    expect($delivery->refresh()->only('status', 'attempts', 'response_status', 'error', 'next_attempt_at'))->toBe([
        'status' => 'failed',
        'attempts' => 2,
        'response_status' => null,
        'error' => __('sk-webhooks.errors.host_private', ['host' => 'hooks.example.test']),
        'next_attempt_at' => null,
    ])->and(DB::table('jobs')->count())->toBe(0);
});

it('tries again when the name does not resolve or the connection fails', function (): void {
    $this->guard->ips = [];
    $delivery = whdSend(whdDelivery());
    expect($delivery->status)->toBe(WebhookDelivery::STATUS_PENDING)
        ->and($delivery->error)->toBe(__('sk-webhooks.errors.host_not_found', ['host' => 'hooks.example.test']))
        ->and($delivery->next_attempt_at->getTimestamp())->toBe(now()->getTimestamp() + 60);

    $this->guard->ips = ['93.184.216.34'];
    Http::fake(Http::failedConnection('cURL error 28: Timed out for https://hooks.example.test/in?token=sentinel-query'));
    $this->travel(60)->seconds();
    whdWork();

    expect($delivery->refresh()->status)->toBe(WebhookDelivery::STATUS_PENDING)
        ->and($delivery->attempts)->toBe(2)
        ->and($delivery->error)->toBe(__('sk-webhooks.errors.request_failed', ['reason' => 'cURL 28, '.curl_strerror(28)]))
        ->and($delivery->duration_ms)->toBeInt()
        ->and($delivery->next_attempt_at->getTimestamp())->toBe(now()->getTimestamp() + 300);
});

it('sends nothing to a disabled endpoint', function (): void {
    $delivery = whdDelivery();
    $delivery->endpoint->update(['is_active' => false]);

    whdSend($delivery);

    Http::assertNothingSent();
    expect($delivery->only('status', 'attempts', 'error'))
        ->toBe(['status' => 'failed', 'attempts' => 0, 'error' => __('sk-webhooks.errors.endpoint_disabled')]);
});

it('keeps the outcome of a request that was under way when the endpoint was disabled', function (int $answer, string $status): void {
    $delivery = whdDelivery();
    Http::fake(function () use ($delivery, $answer) {
        $endpoint = $delivery->endpoint;
        app(UpdateWebhookEndpointAction::class)->execute($endpoint, new WebhookEndpointDTO($endpoint->name, $endpoint->url, $endpoint->events, false));

        return Http::response('', $answer);
    });

    whdSend($delivery);

    expect($delivery->only('status', 'response_status', 'next_attempt_at'))
        ->toBe(['status' => $status, 'response_status' => $answer, 'next_attempt_at' => null])
        ->and(DB::table('jobs')->count())->toBe(0);
})->with([[200, 'succeeded'], [500, 'failed']]);

it('makes a single attempt on the sync driver', function (): void {
    config()->set('queue.default', 'sync');
    whdAnswer(500);
    $delivery = whdDelivery();

    app(WebhookDispatcher::class)->dispatch($delivery);

    Http::assertSentCount(1);
    expect($delivery->refresh()->only('status', 'attempts', 'next_attempt_at'))->toBe(['status' => 'failed', 'attempts' => 1, 'next_attempt_at' => null]);
});

it('waits less than the 12 hours SQS allows', function (): void {
    config()->set('starter-kit.webhooks.backoff', [60, 300, 1800, 7200, 86400]);
    whdAnswer(500);
    $delivery = whdDelivery();
    $delivery->update(['attempts' => 4]);
    $sqs = Mockery::mock(SqsJob::class);
    $sqs->shouldReceive('attempts')->andReturn(5);
    $sqs->shouldReceive('release')->once()->with(43_000);

    app()->call([(new DeliverWebhookJob($delivery->id))->setJob($sqs), 'handle']);

    expect($delivery->refresh()->next_attempt_at->getTimestamp())->toBe(now()->getTimestamp() + 43_000);
});

it('takes its limits from the config, also from one without the block', function (): void {
    $job = new DeliverWebhookJob(1);
    expect($job->tries)->toBe(6)->and($job->timeout)->toBe(30);

    config()->set('starter-kit.webhooks', ['backoff' => ['10'], 'timeout' => 5]);
    $job = new DeliverWebhookJob(1);
    expect($job->tries)->toBe(2)->and($job->timeout)->toBe(20);

    config()->set('starter-kit.webhooks', null);
    $job = new DeliverWebhookJob(1);
    expect($job->tries)->toBe(6)->and($job->timeout)->toBe(30);
});

it('queues on the configured queue', function (): void {
    config()->set('starter-kit.webhooks.queue', 'webhooks');

    app(WebhookDispatcher::class)->dispatch(whdDelivery());

    expect(DB::table('jobs')->value('queue'))->toBe('webhooks');
});

it('closes the row when the push fails, so that it can be sent by hand', function (): void {
    Exceptions::fake();
    Schema::rename('jobs', 'jobs_gone');
    $delivery = whdDelivery();

    app(WebhookDispatcher::class)->dispatch($delivery);

    expect($delivery->refresh()->only('status', 'error'))->toBe(['status' => 'failed', 'error' => __('sk-webhooks.errors.queue_failed')]);
    Exceptions::assertReportedCount(1);

    Schema::rename('jobs_gone', 'jobs');
    whdAnswer(200);
    app(RetryDeliveryAction::class)->execute($delivery);
    whdWork();
    expect($delivery->refresh()->status)->toBe(WebhookDelivery::STATUS_SUCCEEDED);
});

it('closes the row of a worker that died, but not a finished one', function (): void {
    $delivery = whdDelivery();
    $delivery->update(['attempts' => 6, 'next_attempt_at' => now()->addSeconds(30)]);

    (new DeliverWebhookJob($delivery->id))->failed(null);
    expect($delivery->refresh()->only('status', 'error', 'next_attempt_at'))
        ->toBe(['status' => 'failed', 'error' => __('sk-webhooks.errors.worker_stopped'), 'next_attempt_at' => null]);

    $delivery->update(['status' => WebhookDelivery::STATUS_SUCCEEDED, 'error' => null]);
    (new DeliverWebhookJob($delivery->id))->failed(new RuntimeException('late'));
    expect($delivery->refresh()->only('status', 'error'))->toBe(['status' => 'succeeded', 'error' => null]);
});

it('waits for the end of a request that another worker has in flight', function (): void {
    whdAnswer(200);
    $delivery = whdDelivery();
    $delivery->update(['attempts' => 1, 'next_attempt_at' => now()->addSeconds(30)]);

    whdSend($delivery);
    Http::assertNothingSent();
    expect($delivery->status)->toBe(WebhookDelivery::STATUS_PENDING);

    // The other worker never came back.
    $this->travel(30)->seconds();
    whdWork();
    Http::assertSentCount(1);
    expect($delivery->refresh()->only('status', 'attempts'))->toBe(['status' => 'succeeded', 'attempts' => 2]);
});

it('sends a finished delivery again with the same id', function (string $status): void {
    whdAnswer(200, 'fine');
    $delivery = whdDelivery();
    $delivery->update(['status' => $status, 'attempts' => 6, 'response_status' => 500, 'error' => 'old']);
    $uuid = $delivery->uuid;

    app(RetryDeliveryAction::class)->execute($delivery);
    expect($delivery->refresh()->only('status', 'attempts', 'response_status', 'error'))
        ->toBe(['status' => 'pending', 'attempts' => 0, 'response_status' => null, 'error' => null]);

    whdWork();
    expect($delivery->refresh()->only('uuid', 'status', 'attempts', 'response_excerpt'))
        ->toBe(['uuid' => $uuid, 'status' => 'succeeded', 'attempts' => 1, 'response_excerpt' => 'fine']);
})->with([WebhookDelivery::STATUS_SUCCEEDED, WebhookDelivery::STATUS_FAILED]);

it('answers a second click with 422 and sends once', function (): void {
    whdAnswer(200);
    $delivery = whdDelivery();
    $delivery->update(['status' => WebhookDelivery::STATUS_FAILED]);
    $stale = $delivery->replicate()->setAttribute('id', $delivery->id);

    app(RetryDeliveryAction::class)->execute($delivery);
    expect(fn () => app(RetryDeliveryAction::class)->execute($stale))
        ->toThrow(fn (ApiException $e) => expect($e->getStatusCode())->toBe(422));

    whdWork();
    Http::assertSentCount(1);
});

it('reopens a pending delivery whose job was lost, once', function (?int $nextAttemptIn): void {
    whdAnswer(200);
    $delivery = whdDelivery();
    $delivery->update(['attempts' => 2, 'next_attempt_at' => $nextAttemptIn === null ? null : now()->addSeconds($nextAttemptIn)]);

    // Not overdue yet: the job may only be slow.
    $this->travel(($nextAttemptIn ?? 0) + 14 * 60)->seconds();
    expect($delivery->refresh()->canRetry())->toBeFalse()
        ->and(fn () => app(RetryDeliveryAction::class)->execute($delivery))->toThrow(ApiException::class);

    $this->travel(2)->minutes();
    expect($delivery->canRetry())->toBeTrue();
    app(RetryDeliveryAction::class)->execute($delivery);
    expect($delivery->refresh()->canRetry())->toBeFalse()
        ->and(fn () => app(RetryDeliveryAction::class)->execute($delivery))->toThrow(ApiException::class);

    whdWork();
    Http::assertSentCount(1);
    expect($delivery->refresh()->status)->toBe(WebhookDelivery::STATUS_SUCCEEDED);
})->with(['never tried' => [null], 'waiting for a retry' => [3600]]);

it('queues a retry only after the transaction around it has committed', function (): void {
    $delivery = whdDelivery();
    $delivery->update(['status' => WebhookDelivery::STATUS_FAILED]);

    DB::transaction(function () use ($delivery): void {
        app(RetryDeliveryAction::class)->execute($delivery);
        expect(DB::table('jobs')->count())->toBe(0);
    });

    expect(DB::table('jobs')->count())->toBe(1);
});

it('ignores a job from before a manual retry', function (): void {
    whdAnswer(500);
    $delivery = whdDelivery();
    $old = (new DeliverWebhookJob($delivery->id))->withFakeQueueInteractions();
    $delivery->update(['status' => WebhookDelivery::STATUS_FAILED, 'attempts' => 6]);
    app(RetryDeliveryAction::class)->execute($delivery);

    app()->call([$old, 'handle']);
    $old->failed(null);
    Http::assertNothingSent();
    $old->assertNotReleased();
    expect($delivery->refresh()->only('status', 'attempts', 'run'))->toBe(['status' => 'pending', 'attempts' => 0, 'run' => 1]);

    // The new job keeps the whole schedule.
    whdWork();
    expect($delivery->refresh()->only('status', 'attempts'))->toBe(['status' => 'pending', 'attempts' => 1])
        ->and($delivery->next_attempt_at)->not->toBeNull();
});

it('reads the delivery and its endpoint from the writer', function (): void {
    whdAnswer(200);
    $delivery = whdDelivery();

    // A replica that has not caught up: the same schema, no rows.
    $replica = new PDO('sqlite::memory:');
    foreach (['sk_webhook_endpoints', 'sk_webhook_deliveries'] as $table) {
        $replica->exec(DB::table('sqlite_master')->where('name', $table)->value('sql'));
    }
    DB::connection()->setReadPdo($replica);
    expect(WebhookDelivery::query()->count())->toBe(0);

    app()->call([(new DeliverWebhookJob($delivery->id))->withFakeQueueInteractions(), 'handle']);

    Http::assertSentCount(1);
    expect(WebhookDelivery::onWriteConnection()->sole()->status)->toBe(WebhookDelivery::STATUS_SUCCEEDED);
});

it('lets two jobs for one delivery take turns', function (): void {
    // The queue handed the same job out twice.
    Http::fakeSequence()->push('', 500)->push('', 500)->push('', 200);
    $delivery = whdDelivery();
    app(WebhookDispatcher::class)->dispatch($delivery);
    app(WebhookDispatcher::class)->dispatch($delivery);

    whdWork();
    Http::assertSentCount(1);
    $this->travel(60)->seconds();
    whdWork();
    Http::assertSentCount(2);
    $this->travel(300)->seconds();
    whdWork();

    Http::assertSentCount(3);
    expect($delivery->refresh()->status)->toBe(WebhookDelivery::STATUS_SUCCEEDED)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('does not send while the request of another job is still open', function (): void {
    $delivery = whdDelivery();
    $other = (new DeliverWebhookJob($delivery->id))->withFakeQueueInteractions();
    $requests = 0;
    Http::fake(function () use ($other, &$requests) {
        if (++$requests === 1) {
            app()->call([$other, 'handle']);
        }

        return Http::response('', 200);
    });

    whdSend($delivery);

    expect($requests)->toBe(1)->and($delivery->only('status', 'attempts'))->toBe(['status' => 'succeeded', 'attempts' => 1]);
    $other->assertReleased(30);
});

it('does not reopen a delivery that was closed during the request', function (): void {
    $delivery = whdDelivery();
    Http::fake(function () use ($delivery) {
        (new DeliverWebhookJob($delivery->id))->failed(null);

        return Http::response('', 500);
    });

    whdSend($delivery);

    expect($delivery->status)->toBe(WebhookDelivery::STATUS_FAILED)->and(DB::table('jobs')->count())->toBe(0);
});

it('writes neither the secret nor the query string anywhere', function (Closure $break): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->message.print_r(array_map(strval(...), array_filter($log->context, fn ($value): bool => $value instanceof Stringable || is_scalar($value))), true);
    });
    $delivery = whdDelivery();
    $secret = substr($delivery->endpoint->secret, 6);
    $break();

    app(WebhookDispatcher::class)->dispatch($delivery);
    $queued = DB::table('jobs')->pluck('payload')->implode('');
    whdWork();
    (new DeliverWebhookJob($delivery->id))->failed(new RuntimeException('https://hooks.example.test/in?token=sentinel-query'));

    $rows = json_encode(DB::table('sk_webhook_deliveries')->get(), JSON_UNESCAPED_SLASHES);
    expect($delivery->refresh()->error)->not->toBeNull();

    foreach ([implode("\n", $logged), $queued, $rows] as $text) {
        expect($text)->not->toContain($secret)->not->toContain('sentinel-query');
    }
})->with([
    'connection error' => [fn () => fn () => Http::fake(Http::failedConnection('cURL error 7: refused for https://hooks.example.test/in?token=sentinel-query'))],
    'unexpected exception' => [fn () => fn () => Http::fake(fn () => throw new RuntimeException('https://hooks.example.test/in?token=sentinel-query'))],
    'error answer' => [fn () => fn () => whdAnswer(500)],
    'unreadable secret' => [fn () => fn () => DB::table('sk_webhook_endpoints')->update(['secret' => 'broken'])],
    'invalid address' => [fn () => fn () => DB::table('sk_webhook_endpoints')->update(['url' => 'http://hooks.example.test/?token=sentinel-query'])],
]);
