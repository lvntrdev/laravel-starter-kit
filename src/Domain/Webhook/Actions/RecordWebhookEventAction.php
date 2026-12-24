<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Actions;

use Closure;
use Illuminate\Support\Facades\DB;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Webhook\Models\WebhookEndpoint;
use Lvntr\StarterKit\Domain\Webhook\WebhookDispatcher;
use stdClass;

/**
 * Action: Store one delivery per active endpoint subscribed to an event.
 *
 * Runs inside whatever raised the event, so nothing here may throw: a failure
 * (a missing table before `migrate` included) is only reported.
 */
class RecordWebhookEventAction extends BaseAction
{
    /**
     * @param  Closure  $payload  see WebhookEventRegistry::register()
     * @param  array<int, mixed>  $arguments  what the event passed to its listener
     */
    public function execute(string $event, Closure $payload, array $arguments = []): void
    {
        rescue(function () use ($event, $payload, $arguments): void {
            $data = $payload(...$arguments);

            if ($data === null) {
                return;
            }

            $timestamp = now('UTC')->toIso8601ZuluString();

            // Encoded now, not at the commit: a model in the data may still change.
            $body = $data instanceof Closure ? null : self::encode($event, $timestamp, $data);

            // An exception in a commit callback would surface in the caller's transaction.
            DB::afterCommit(fn () => rescue(
                fn () => $this->store($event, $body ?? self::encode($event, $timestamp, $data())),
            ));
        });
    }

    /**
     * The body every webhook is sent with.
     *
     * @param  array<string, mixed>  $data
     */
    public static function encode(string $event, string $timestamp, array $data): string
    {
        return json_encode(
            ['type' => $event, 'timestamp' => $timestamp, 'data' => $data ?: new stdClass],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private function store(string $event, string $body): void
    {
        $endpoints = WebhookEndpoint::query()
            ->where('is_active', true)
            ->whereJsonContains('events', $event)
            ->get();

        foreach ($endpoints as $endpoint) {
            // One by one: a failure on one endpoint must not cost the others their row.
            rescue(static fn () => app(WebhookDispatcher::class)->dispatch(
                $endpoint->deliveries()->create(['event' => $event, 'payload' => $body]),
            ));
        }
    }
}
