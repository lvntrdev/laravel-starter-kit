<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\FailedJob\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A row of the framework's failed job table, read where the framework writes it.
 *
 * The `connection` column is the queue connection of the job. Inside this class it
 * must be read with getAttribute(): `$this->connection` is Eloquent's own property.
 *
 * @property int $id
 * @property string $queue
 * @property string $payload
 * @property string $exception
 * @property Carbon $failed_at
 */
class FailedJob extends Model
{
    public $timestamps = false;

    /** May hold personal data and secrets. */
    protected $hidden = ['payload'];

    public function getConnectionName(): ?string
    {
        return config('queue.failed.database') ?? parent::getConnectionName();
    }

    public function getTable(): string
    {
        return (string) config('queue.failed.table', 'failed_jobs');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['failed_at' => 'datetime'];
    }

    public function queueConnection(): string
    {
        return (string) $this->getAttribute('connection');
    }

    /** The id `queue:retry` knows this row by. The `database` driver has no uuid column. */
    public function frameworkId(): string
    {
        return (string) $this->getAttribute(config('queue.failed.driver') === 'database-uuids' ? 'uuid' : 'id');
    }

    /** Read from the JSON only: unserializing the command would run code from the payload. */
    public function jobName(): string
    {
        $name = $this->decodedPayload()['displayName'] ?? null;

        return is_string($name) && $name !== '' ? $name : (string) __('sk-failed-jobs.unknown_job');
    }

    /** `queue:retry` would push an unreadable payload as `null` and then delete the row. */
    public function hasReadablePayload(): bool
    {
        return is_string($this->decodedPayload()['job'] ?? null);
    }

    public function payloadCountsAttempts(): bool
    {
        return isset($this->decodedPayload()['attempts']);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodedPayload(): array
    {
        $payload = json_decode((string) $this->getAttribute('payload'), true);

        return is_array($payload) ? $payload : [];
    }
}
