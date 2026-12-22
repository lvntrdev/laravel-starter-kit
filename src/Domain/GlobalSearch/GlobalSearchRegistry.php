<?php

namespace Lvntr\StarterKit\Domain\GlobalSearch;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Record providers behind the Cmd+K palette.
 *
 * A provider is a closure that receives the search text and the signed-in user
 * and returns rows of ['title' => …, 'url' => …, 'subtitle' => ?, 'icon' => ?].
 * It runs only when the user holds the provider's permission. That permission
 * answers "may they search this type at all"; narrowing the rows to the ones
 * the user may see is the closure's job, which is why it gets the user.
 *
 * Registering an existing key replaces the provider, so an app can swap or
 * forget() the kit's own `users` and `roles`.
 */
class GlobalSearchRegistry
{
    public const MIN_LENGTH = 2;

    /** Rows kept per provider. */
    public const LIMIT = 5;

    /** @var array<string, array{permission: string|null, search: Closure, label: string|null, icon: string}> */
    private array $providers = [];

    /**
     * @param  string|null  $permission  null opens the provider to every signed-in user
     * @param  Closure(string, User): iterable<array{title: string, url: string, subtitle?: string|null, icon?: string|null}>  $search  receives the term and the signed-in user
     * @param  string|null  $label  group heading: a translation key or plain text
     */
    public function register(
        string $key,
        ?string $permission,
        Closure $search,
        ?string $label = null,
        string $icon = 'pi pi-angle-right',
    ): void {
        $this->providers[$key] = compact('permission', 'search', 'label', 'icon');
    }

    public function forget(string $key): void
    {
        unset($this->providers[$key]);
    }

    /**
     * @return list<array{key: string, label: string, items: list<array{title: string, subtitle: string|null, url: string, icon: string}>}>
     */
    public function search(string $term, Authorizable $user): array
    {
        $term = trim($term);

        if (mb_strlen($term) < self::MIN_LENGTH) {
            return [];
        }

        $groups = [];

        foreach ($this->providers as $key => $provider) {
            if ($provider['permission'] !== null && ! $user->can($provider['permission'])) {
                continue;
            }

            // One broken provider must not take the whole palette down.
            try {
                $items = $this->items($provider, $term, $user);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            if ($items !== []) {
                $groups[] = [
                    'key' => $key,
                    'label' => $provider['label'] === null ? Str::headline($key) : (string) __($provider['label']),
                    'items' => $items,
                ];
            }
        }

        return $groups;
    }

    /**
     * @param  array{permission: string|null, search: Closure, label: string|null, icon: string}  $provider
     * @return list<array{title: string, subtitle: string|null, url: string, icon: string}>
     */
    private function items(array $provider, string $term, Authorizable $user): array
    {
        return collect(($provider['search'])($term, $user))
            ->take(self::LIMIT)
            ->map(static fn (array $row): array => [
                'title' => (string) $row['title'],
                'subtitle' => $row['subtitle'] ?? null,
                'url' => (string) $row['url'],
                'icon' => $row['icon'] ?? $provider['icon'],
            ])
            ->values()
            ->all();
    }
}
