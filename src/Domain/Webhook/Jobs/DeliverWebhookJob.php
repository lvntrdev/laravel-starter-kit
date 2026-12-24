<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Jobs;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SqsJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookHostNotFound;
use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookUrlRefused;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookDelivery;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookSignature;
use Lvntr\StarterKit\Domain\Webhook\WebhookUrlGuard;
use Throwable;

/**
 * Sends one delivery, and releases itself until it is accepted or the retries run out.
 *
 * The row decides, not the job: an attempt is taken with a conditional update that
 * also sets `next_attempt_at` past the end of the request. Two jobs for one row (a
 * redelivery) therefore take turns instead of sending side by side. A job left over
 * from before a manual retry has the number of an older run and does nothing.
 */
final class DeliverWebhookJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    private const CONNECT_TIMEOUT = 5;

    private const EXCERPT_LENGTH = 1000;

    // SQS keeps a received message hidden for 12 hours at most, the request included.
    private const SQS_MAX_DELAY = 43_000;

    public int $tries;

    public int $timeout;

    public function __construct(public readonly int $deliveryId, public readonly int $run = 0)
    {
        $this->tries = count($this->backoffSchedule()) + 1;
        // The rest is for the DNS lookup and the database.
        $this->timeout = $this->httpTimeout() + 15;
    }

    public function handle(WebhookUrlGuard $guard): void
    {
        // Not from a replica: it may not have the row yet, and this job is its only one.
        $delivery = WebhookDelivery::onWriteConnection()->find($this->deliveryId);

        if ($delivery === null || $delivery->run !== $this->run || $delivery->status !== WebhookDelivery::STATUS_PENDING) {
            return;
        }

        if ($delivery->next_attempt_at?->isFuture()) {
            // Released, not dropped: this may be the only job the row has left.
            $this->release($this->allowedDelay((int) ceil(now()->diffInSeconds($delivery->next_attempt_at))));

            return;
        }

        $endpoint = WebhookEndpoint::onWriteConnection()->find($delivery->endpoint_id);

        if ($endpoint === null || ! $endpoint->is_active) {
            WebhookDelivery::giveUp($delivery->id, $this->run, __('sk-webhooks.errors.endpoint_disabled'));

            return;
        }

        $attempt = $delivery->attempts + 1;

        if (! $this->claim($delivery->id, $attempt)) {
            return;
        }

        $refused = false;

        try {
            $outcome = $this->send($delivery, $endpoint, $guard->resolve($endpoint->url));
        } catch (WebhookUrlRefused $e) {
            $refused = true;
            $outcome = ['error' => $e->getMessage()];
        } catch (WebhookHostNotFound $e) {
            $outcome = ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            // For example a secret that no longer decrypts.
            $outcome = ['error' => __('sk-webhooks.errors.request_failed', ['reason' => $this->reason($e)])];
        }

        // The endpoint may have been disabled during the request. Locked until the outcome
        // is written: disabling closes what waits, and must not miss a row that waits again.
        $delay = DB::transaction(function () use ($delivery, $endpoint, $attempt, $outcome, $refused): ?int {
            $active = WebhookEndpoint::query()->whereKey($endpoint->id)->where('is_active', true)->lockForUpdate()->exists();

            return $this->finish($delivery->id, $attempt, $outcome, $active && ! $refused);
        }, attempts: 5); // SQLite answers "database is locked" here; a lost outcome would send the webhook twice.

        if ($delay !== null) {
            $this->release($delay);
        }
    }

    /** Runs when the worker was killed or the database failed, never for a refused delivery. */
    public function failed(?Throwable $exception): void
    {
        WebhookDelivery::giveUp($this->deliveryId, $this->run, __('sk-webhooks.errors.worker_stopped'));
    }

    private function claim(int $id, int $attempt): bool
    {
        return WebhookDelivery::query()
            ->whereKey($id)
            ->where('run', $this->run)
            ->where('status', WebhookDelivery::STATUS_PENDING)
            ->where('attempts', $attempt - 1)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update([
                ...WebhookDelivery::NO_OUTCOME,
                'attempts' => $attempt,
                'last_attempt_at' => now(),
                'next_attempt_at' => now()->addSeconds($this->timeout),
            ]) === 1;
    }

    /**
     * @param  array{host: string, port: int, ips: list<string>}  $target
     * @return array{response_status: int|null, response_excerpt: string|null, duration_ms: int, error: string|null}
     */
    private function send(WebhookDelivery $delivery, WebhookEndpoint $endpoint, array $target): array
    {
        $timestamp = now()->getTimestamp();
        $signature = WebhookSignature::sign($endpoint->secret, $delivery->uuid, $timestamp, $delivery->payload);

        // Keeps the start of the answer and drops the rest. A sink that accepts less
        // than it is given would turn a long 200 answer into a transport error.
        $answer = '';
        $sink = StreamWrapper::getResource(FnStream::decorate(Utils::streamFor(), [
            'write' => static function (string $chunk) use (&$answer): int {
                // Four bytes is the longest UTF-8 character.
                $answer .= substr($chunk, 0, self::EXCERPT_LENGTH * 4 - strlen($answer));

                return strlen($chunk);
            },
        ]));

        $response = $error = null;
        $startedAt = hrtime(true);

        try {
            $response = Http::withHeaders([
                'webhook-id' => $delivery->uuid,
                'webhook-timestamp' => (string) $timestamp,
                'webhook-signature' => $signature,
            ])
                ->withBody($delivery->payload, 'application/json')
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout($this->httpTimeout())
                ->withoutRedirecting()
                ->withOptions([
                    // An empty string also switches off HTTPS_PROXY; a proxy would do its own lookup.
                    'proxy' => '',
                    'sink' => $sink,
                    'curl' => $this->pin($target),
                ])
                ->post($endpoint->url);
        } catch (RequestException $e) {
            // The connection broke after the status line of an error answer.
            $response = $e->response;
        } catch (Throwable $e) {
            // Not reported: the message can hold the full URL.
            $error = __('sk-webhooks.errors.request_failed', ['reason' => $this->reason($e)]);
        }

        if ($response !== null && ! $response->successful()) {
            $error = __('sk-webhooks.errors.http_status', ['status' => $response->status()]);
        }

        $excerpt = mb_substr(mb_scrub($answer, 'UTF-8'), 0, self::EXCERPT_LENGTH, 'UTF-8');

        return [
            'response_status' => $response?->status(),
            'response_excerpt' => $excerpt === '' ? null : $excerpt,
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'error' => $error,
        ];
    }

    /**
     * Makes curl connect to the checked addresses instead of asking the DNS again.
     *
     * @param  array{host: string, port: int, ips: list<string>}  $target
     * @return array<int, list<string>>
     */
    private function pin(array $target): array
    {
        // The URL already holds the checked address, and curl looks nothing up.
        if (filter_var($target['host'], FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $ips = array_map(static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $target['ips']);

        return [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:".implode(',', $ips)]];
    }

    /**
     * @param  array{error: string|null, response_status?: int|null, response_excerpt?: string|null, duration_ms?: int}  $outcome
     * @return int|null seconds until the next attempt; null when there is none
     */
    private function finish(int $id, int $attempt, array $outcome, bool $mayRetry): ?int
    {
        $delay = $this->backoffSchedule()[$attempt - 1] ?? null;

        // `sync` cannot wait, and a release after the last try would only fail the job.
        $retry = $outcome['error'] !== null
            && $mayRetry
            && $delay !== null
            && $this->job !== null
            && ! $this->job instanceof SyncJob
            && $this->attempts() < $this->tries;

        $delay = $this->allowedDelay((int) $delay);

        $written = WebhookDelivery::query()
            ->whereKey($id)
            ->where('run', $this->run)
            ->where('status', WebhookDelivery::STATUS_PENDING)
            ->where('attempts', $attempt)
            ->update([
                ...$outcome,
                'status' => match (true) {
                    $outcome['error'] === null => WebhookDelivery::STATUS_SUCCEEDED,
                    $retry => WebhookDelivery::STATUS_PENDING,
                    default => WebhookDelivery::STATUS_FAILED,
                },
                'next_attempt_at' => $retry ? now()->addSeconds($delay) : null,
            ]);

        return $retry && $written === 1 ? $delay : null;
    }

    /** What went wrong, without the exception message. */
    private function reason(Throwable $e): string
    {
        return preg_match('/^cURL error (\d+)/', $e->getMessage(), $match) === 1
            ? 'cURL '.$match[1].', '.curl_strerror((int) $match[1])
            : class_basename($e);
    }

    private function allowedDelay(int $seconds): int
    {
        return $this->job instanceof SqsJob ? min($seconds, self::SQS_MAX_DELAY) : $seconds;
    }

    /** @return list<int> */
    private function backoffSchedule(): array
    {
        return array_values(array_map('intval', (array) config('starter-kit.webhooks.backoff', [60, 300, 1800, 7200, 21600])));
    }

    private function httpTimeout(): int
    {
        // Zero would mean no limit at all.
        return max(1, (int) config('starter-kit.webhooks.timeout', 15) ?: 15);
    }
}
