<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event for one endpoint, with the outcome of its last attempt.
 *
 * @property int $id
 * @property string $uuid
 * @property int $endpoint_id
 * @property string $event
 * @property string $payload the exact text that is sent and signed
 * @property string $status
 * @property int $attempts
 * @property int $run goes up with every manual retry; a job of an older run does nothing
 * @property int|null $response_status
 * @property string|null $response_excerpt
 * @property int|null $duration_ms
 * @property string|null $error
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WebhookEndpoint $endpoint
 */
class WebhookDelivery extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    /** What an attempt starts from. */
    public const NO_OUTCOME = [
        'response_status' => null,
        'response_excerpt' => null,
        'duration_ms' => null,
        'error' => null,
    ];

    private const OVERDUE_MINUTES = 15;

    protected $table = 'sk_webhook_deliveries';

    protected $fillable = [
        'endpoint_id',
        'event',
        'payload',
        'status',
        'attempts',
        'run',
        'response_status',
        'response_excerpt',
        'duration_ms',
        'error',
        'last_attempt_at',
        'next_attempt_at',
    ];

    /**
     * Mirrors the column defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'attempts' => 0,
        'run' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'endpoint_id' => 'integer',
            'attempts' => 'integer',
            'run' => 'integer',
            'response_status' => 'integer',
            'duration_ms' => 'integer',
            'last_attempt_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    /**
     * The primary key stays an auto-increment.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id');
    }

    /**
     * Finished, or pending with its attempt long overdue: the job was lost, for
     * example with a cleared queue. A job that turns up after all belongs to an
     * older run and does nothing.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function retryable(Builder $query): void
    {
        $overdue = now()->subMinutes(self::OVERDUE_MINUTES);

        $query->where(fn (Builder $query) => $query
            ->where('status', '!=', self::STATUS_PENDING)
            ->orWhere('next_attempt_at', '<', $overdue)
            ->orWhere(fn (Builder $query) => $query->whereNull('next_attempt_at')->where('updated_at', '<', $overdue)));
    }

    /**
     * Pending without a request under way. An attempt clears the last error and sets
     * `next_attempt_at` past its own end; a row that waits for a retry has an error.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waiting(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING)->where(fn (Builder $query) => $query
            ->where('attempts', 0)
            ->orWhereNotNull('error')
            ->orWhere('next_attempt_at', '<=', now()));
    }

    /** The rule of retryable() for a loaded row. */
    public function canRetry(): bool
    {
        return $this->status !== self::STATUS_PENDING
            || ($this->next_attempt_at ?? $this->updated_at)?->lt(now()->subMinutes(self::OVERDUE_MINUTES)) === true;
    }

    /** Closes a delivery that is still pending in this run; a finished one keeps its outcome. */
    public static function giveUp(int $id, int $run, string $error): void
    {
        self::query()
            ->whereKey($id)
            ->where('run', $run)
            ->where('status', self::STATUS_PENDING)
            ->update(['status' => self::STATUS_FAILED, 'error' => $error, 'next_attempt_at' => null]);
    }
}
