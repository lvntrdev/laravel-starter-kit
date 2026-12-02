<?php

use Illuminate\Filesystem\Filesystem;
use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Lvntr\StarterKit\Console\Commands\UpdateCommand;

/*
| sk:install (AST) and sk:update (string splice) both inject the kit's
| S3-compatible disks into the app's config/filesystems.php. R2 has no
| regions, but the S3 client needs one: its disk must default to `auto`.
*/

it('injects the r2 disk with an auto region default', function (string $command): void {
    $dir = sys_get_temp_dir().'/sk-fs-inject-'.uniqid();
    mkdir($dir);
    copy(base_path('config/filesystems.php'), "{$dir}/filesystems.php");
    $this->app->useConfigPath($dir);

    try {
        $instance = new $command;
        (new ReflectionProperty($instance, 'files'))->setValue($instance, new Filesystem);
        (new ReflectionMethod($instance, 'injectFilesystemsConfig'))->invoke($instance);

        $source = file_get_contents("{$dir}/filesystems.php");
        $disks = (require "{$dir}/filesystems.php")['disks'];

        expect($source)->toContain("env('R2_REGION', 'auto')")
            ->and($source)->not->toContain("env('HETZNER_S3_REGION', 'auto')")
            ->and($disks['r2']['driver'])->toBe('s3')
            ->and($disks['r2']['region'])->toBe('auto')
            ->and($disks['r2']['visibility'])->toBe('private');
    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
})->with([
    'install' => fn (): string => InstallCommand::class,
    'update' => fn (): string => UpdateCommand::class,
]);
