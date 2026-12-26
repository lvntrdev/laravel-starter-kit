<?php

use Illuminate\Support\Facades\File;
use Lvntr\ApiDock\ApiDockServiceProvider;
use Lvntr\StarterKit\Support\KitDependencies;
use Lvntr\StarterKit\Tests\TestCase;

uses(TestCase::class);

test('returns an array', function () {
    expect(KitDependencies::missing())->toBeArray();
});

test('an installed kit dependency never appears as missing', function () {
    expect(KitDependencies::missing())->not->toContain('dedoc/scramble');
});

test('php and ext-* entries are never reported as missing packages', function () {
    $missing = KitDependencies::missing();

    expect($missing)->not->toContain('php');

    foreach ($missing as $name) {
        expect($name)->not->toStartWith('ext-');
    }
});

test('rootPinned reports kit-managed lvntr packages the root composer.json requires directly', function () {
    $path = tempnam(sys_get_temp_dir(), 'sk_root_composer_');
    file_put_contents($path, json_encode([
        'require' => ['laravel/framework' => '^13.0', 'lvntr/laravel-starter-kit' => '^13.8'],
        'require-dev' => ['lvntr/api-dock' => '^0.0.3'],
    ]));

    try {
        expect(KitDependencies::rootPinned($path))->toBe(['lvntr/api-dock']);
    } finally {
        unlink($path);
    }
});

test('api-dock 1.x needs published assets only when the app published the older view', function () {
    // A second view directory: Laravel looks for overrides in every one of them.
    $views = sys_get_temp_dir().'/sk_views_'.uniqid();
    config(['view.paths' => [sys_get_temp_dir().'/sk_no_views', $views]]);

    expect(KitDependencies::apiDockNeedsPublishedAssets())->toBeFalse();

    File::ensureDirectoryExists($views.'/vendor/api-dock');
    File::put($views.'/vendor/api-dock/docs.blade.php', '');

    try {
        expect(KitDependencies::apiDockNeedsPublishedAssets())->toBeTrue();
    } finally {
        File::deleteDirectory($views);
    }
})->skip(fn () => ! method_exists(ApiDockServiceProvider::class, 'css'), 'api-dock 0.0.x always needs them.');

test('rootPinned is empty when the root composer.json is missing or clean', function () {
    expect(KitDependencies::rootPinned('/nonexistent/composer.json'))->toBe([]);

    $path = tempnam(sys_get_temp_dir(), 'sk_root_composer_');
    file_put_contents($path, json_encode(['require' => ['lvntr/laravel-starter-kit' => '^13.8']]));

    try {
        expect(KitDependencies::rootPinned($path))->toBe([]);
    } finally {
        unlink($path);
    }
});
