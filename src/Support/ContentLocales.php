<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Support;

use App\Models\ContentLanguage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * The languages translatable CONTENT is written in (`content_languages`), as
 * opposed to the languages the panel is shown in (`app.languages`).
 *
 * The backend half of `resolveContentLocales()` in FormBuilder/core/locales.ts:
 * validation and search must walk the locales the form rendered. Falls back to
 * the UI languages the same way — model missing, table missing or empty.
 */
final class ContentLocales
{
    /**
     * Same key and shape ({code: name}) as the app-owned
     * HandleInertiaRequests::availableContentLocales(), which ContentLanguage
     * flushes on every write.
     */
    private const AVAILABLE_KEY = 'content_languages:available';

    private const DEFAULT_KEY = 'content_languages:default';

    /**
     * @return array<string, string> {code: name}, in display order
     */
    public static function all(): array
    {
        $locales = self::read(self::AVAILABLE_KEY, static fn (): array => ContentLanguage::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('code')
            ->pluck('name', 'code')
            ->all());

        return $locales === null || $locales === [] ? (array) config('app.languages', []) : $locales;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_map('strval', array_keys(self::all()));
    }

    /**
     * The default content language, else the UI default, else the first one.
     */
    public static function default(): string
    {
        $keys = self::keys();

        $stored = self::read(self::DEFAULT_KEY, static fn (): array => ContentLanguage::query()
            ->where('is_active', true)
            ->where('is_default', true)
            ->limit(1)
            ->pluck('code')
            ->all());

        foreach ([$stored[0] ?? null, sk_default_locale()] as $candidate) {
            if (is_string($candidate) && in_array($candidate, $keys, true)) {
                return $candidate;
            }
        }

        return $keys[0] ?? sk_default_locale();
    }

    public static function flush(): void
    {
        Cache::memo()->forget(self::AVAILABLE_KEY);
        Cache::memo()->forget(self::DEFAULT_KEY);
    }

    /**
     * @param  callable(): array<int|string, string>  $query
     * @return array<int|string, string>|null null when the source is not there
     */
    private static function read(string $key, callable $query): ?array
    {
        if (! class_exists(ContentLanguage::class)) {
            return null;
        }

        try {
            // Memoized: API resources resolve the default once per row.
            return Cache::memo()->remember($key, 3600, $query);
        } catch (QueryException) {
            return null;
        }
    }
}
