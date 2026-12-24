<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Models;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A provider account linked to a user.
 *
 * The identity is `provider` + `provider_user_id`; `email` is for display only.
 *
 * @property int $id
 * @property string $user_id
 * @property string $provider
 * @property string $provider_user_id
 * @property string|null $email
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SocialAccount extends Model
{
    protected $table = 'sk_social_accounts';

    protected $fillable = [
        'user_id',
        'provider',
        'provider_user_id',
        'email',
        'last_used_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * Record each link and unlink in the activity log.
     *
     * Links removed by RevokeUserAccessAction fire no event; their number is in
     * that action's log line.
     */
    protected static function booted(): void
    {
        static::created(static fn (self $account) => $account->logChange('created', 'Social account linked'));
        static::deleted(static fn (self $account) => $account->logChange('deleted', 'Social account unlinked'));
    }

    private function logChange(string $event, string $description): void
    {
        $logger = activity('audit');
        $user = $this->user()->first();

        if ($user !== null) {
            $logger->performedOn($user);
        }

        // The provider only: its id and email are personal data.
        $logger
            ->event($event)
            ->withProperties(['provider' => $this->provider])
            ->log($description);
    }

    /**
     * Null when the owner is soft-deleted.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
