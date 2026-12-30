<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

afterEach(function (): void {
    File::delete([base_path('.env'), base_path('.env.example')]);
});

it('keeps installation-specific names and ports out of shared examples', function (): void {
    File::put(base_path('.env'), "CACHE_PREFIX=tenant_a\nREDIS_PREFIX=custom\nSESSION_COOKIE=tenant_session\nHORIZON_PREFIX=tenant\nINERTIA_SSR_PORT=23456\nINERTIA_SSR_ENABLED=true\n");
    File::put(base_path('.env.example'), "APP_NAME=Example\n");

    Artisan::call('env:sync');

    expect(file_get_contents(base_path('.env.example')))->toContain("INERTIA_SSR_ENABLED=false\n")
        ->not->toContain('tenant', 'custom', '23456', 'INERTIA_SSR_ENABLED=true');
});
