<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\DatatableView\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A named state of a table: search, sorting, page size, filters and columns.
 *
 * @property int $id
 * @property string $user_id
 * @property string $table_key
 * @property string $name
 * @property string $name_hash
 * @property array{search: string|null, sortKey: string|null, sortOrder: string, perPage: int, filters: array<string, mixed>, order: list<string>, hidden: list<string>} $payload
 * @property bool $is_shared
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DatatableView extends Model
{
    protected $table = 'sk_datatable_views';

    protected $fillable = [
        'user_id',
        'table_key',
        'name',
        'name_hash',
        'payload',
        'is_shared',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_shared' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'is_shared' => 'boolean',
        ];
    }

    /** Names that differ only in case are the same view. */
    public static function hashName(string $name): string
    {
        return hash('sha256', mb_strtolower(trim($name)));
    }

    /**
     * The only way a view may be looked up: the user's own and the shared ones of one table.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, string $userId, string $tableKey): void
    {
        $query->where('table_key', $tableKey)
            ->where(fn (Builder $q) => $q->where('user_id', $userId)->orWhere('is_shared', true));
    }

    public function isOwnedBy(string $userId): bool
    {
        // A cast, because the key is an integer where the app's users table has one.
        return (string) $this->user_id === $userId;
    }
}
