<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Storage\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Lvntr\StarterKit\Domain\Storage\StorageMigrationRunner;

/**
 * One storage-provider migration or verify run.
 *
 * Carries progress counters, the resume cursor (`cursor_media_id`), the
 * capped problem-row report and — through `status` — the lock that keeps a
 * single run active at a time.
 *
 * @property int $id
 * @property string $mode
 * @property string|null $from_disk
 * @property string $to_disk
 * @property string|null $disk_fingerprint
 * @property string $status
 * @property int|null $cursor_media_id
 * @property int $total
 * @property int $processed
 * @property int $migrated
 * @property int $skipped
 * @property int $missing
 * @property int $mismatched
 * @property int $failed
 * @property int|null $remaining_on_source
 * @property array<int, array<string, mixed>>|null $report
 * @property string|null $error
 * @property string|null $started_by_user_id
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StorageMigrationRun extends Model
{
    public const MODE_MIGRATE = 'migrate';

    public const MODE_VERIFY = 'verify';

    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';

    public const STATUS_FAILED = 'failed';

    /** @see StorageMigrationRunner::transitionDisks() */
    public const TRANSITION_CACHE_KEY = 'storage_migration:transition_disks';

    protected $table = 'storage_migration_runs';

    protected static function booted(): void
    {
        static::saved(static fn () => Cache::forget(self::TRANSITION_CACHE_KEY));
    }

    protected $fillable = [
        'mode',
        'from_disk',
        'to_disk',
        'disk_fingerprint',
        'status',
        'cursor_media_id',
        'total',
        'processed',
        'migrated',
        'skipped',
        'missing',
        'mismatched',
        'failed',
        'remaining_on_source',
        'report',
        'error',
        'started_by_user_id',
        'started_at',
        'finished_at',
    ];

    /**
     * Mirrors the column defaults so a freshly made instance reads the same
     * values the database would store.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'total' => 0,
        'processed' => 0,
        'migrated' => 0,
        'skipped' => 0,
        'missing' => 0,
        'mismatched' => 0,
        'failed' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cursor_media_id' => 'integer',
            'total' => 'integer',
            'processed' => 'integer',
            'migrated' => 'integer',
            'skipped' => 'integer',
            'missing' => 'integer',
            'mismatched' => 'integer',
            'failed' => 'integer',
            'remaining_on_source' => 'integer',
            'report' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Runs that still hold the single-active-run lock (pending or running).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_RUNNING]);
    }
}
