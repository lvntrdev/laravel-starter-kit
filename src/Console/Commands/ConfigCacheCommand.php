<?php

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Foundation\Console\ConfigCacheCommand as BaseConfigCacheCommand;
use Lvntr\StarterKit\Domain\Setting\SettingService;

/**
 * Laravel's `config:cache`, with the stored settings kept out of the file.
 *
 * Swapped in by StarterKitServiceProvider, so `optimize` and
 * `Artisan::call('config:cache')` are covered too.
 *
 * @see SettingService::withoutStoredSettings()
 */
class ConfigCacheCommand extends BaseConfigCacheCommand
{
    /**
     * @return array<string, mixed>
     */
    protected function getFreshConfiguration()
    {
        return SettingService::withoutStoredSettings(fn (): array => parent::getFreshConfiguration());
    }
}
