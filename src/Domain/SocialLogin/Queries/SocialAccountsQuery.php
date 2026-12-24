<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\SocialLogin\Queries;

use Illuminate\Contracts\Auth\Authenticatable;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;

/**
 * Query: The providers a user can link, and the ones they linked. A linked one
 * stays listed after an admin switched it off, so it can still be removed.
 */
class SocialAccountsQuery
{
    /**
     * @return list<array{provider: string, label: string, icon: string, linked: bool, email: string|null, linked_at: string|null, last_used_at: string|null}>
     */
    public function get(Authenticatable $user): array
    {
        $linked = SocialAccount::query()
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->get()
            ->keyBy('provider');

        $enabled = SocialProviders::enabled();
        $accounts = [];

        foreach (SocialProviders::keys() as $key) {
            $account = $linked->get($key);

            if ($account === null && ! in_array($key, $enabled, true)) {
                continue;
            }

            $accounts[] = [
                'provider' => $key,
                'label' => SocialProviders::label($key),
                'icon' => SocialProviders::icon($key),
                'linked' => $account !== null,
                'email' => $account?->email,
                'linked_at' => to_api_date($account?->created_at),
                'last_used_at' => to_api_date($account?->last_used_at),
            ];
        }

        return $accounts;
    }
}
