<?php

/*
|--------------------------------------------------------------------------
| remove:sk-domain — undoes what make:sk-domain wrote
|--------------------------------------------------------------------------
|
| bootGeneratorTree() lives in MakeDomainCommandTest.php and gftArgs() in
| MakeDomainFieldTypesTest.php, so run the directory, not this file alone.
|
*/

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

afterEach(function () {
    if (isset($this->generatorTree)) {
        (new Filesystem)->deleteDirectory($this->generatorTree);
    }
});

/** A generator tree with the kit's own files that make:sk-domain edits. */
function grdTree(): string
{
    $dir = bootGeneratorTree();

    foreach (['app/Providers/DomainServiceProvider.php', 'config/permission-resources.php', 'resources/js/types/index.ts'] as $file) {
        (new Filesystem)->ensureDirectoryExists(dirname("{$dir}/{$file}"));
        copy(dirname(__DIR__, 3)."/stubs/{$file}", "{$dir}/{$file}");
    }

    return $dir;
}

/** @return array<string, string> content by relative path */
function grdFiles(string $dir): array
{
    return collect((new Filesystem)->allFiles($dir))
        ->mapWithKeys(fn (SplFileInfo $file) => [Str::after($file->getPathname(), $dir.'/') => file_get_contents($file->getPathname())])
        ->sortKeys()
        ->all();
}

function grdArgs(string $name): array
{
    return gftArgs(['name' => $name, '--fields' => 'title:string', '--with' => 'policy,factory,seeder,test,permissions,export', '--relations' => null]);
}

it('leaves nothing of a generated domain behind', function (string $name) {
    $dir = grdTree();
    $before = grdFiles($dir);

    expect(Artisan::call('make:sk-domain', grdArgs($name)))->toBe(0)
        ->and(count(grdFiles($dir)))->toBeGreaterThan(count($before) + 20)
        ->and(Artisan::call('remove:sk-domain', ['name' => $name, '--force' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('⚠  ');

    $after = grdFiles($dir);
    // The Event import stays: a domain added by hand may use it.
    unset($before['app/Providers/DomainServiceProvider.php'], $after['app/Providers/DomainServiceProvider.php']);

    expect($after)->toBe($before);
})->with(['SkGenGone', 'SkGenGone/Student']);

it('removes the type export when it is the last line without a line break', function () {
    $dir = grdTree();
    $index = $dir.'/resources/js/types/index.ts';
    file_put_contents($index, "export type { Other } from './other';");

    Artisan::call('make:sk-domain', grdArgs('SkGenGone'));
    expect(file_get_contents($index))->toEndWith("from './sk_gen_gone';");

    Artisan::call('remove:sk-domain', ['name' => 'SkGenGone', '--force' => true]);
    expect(file_get_contents($index))->toBe("export type { Other } from './other';\n");
});

it('keeps the policy and seeder of another domain and reports hand-written permissions', function () {
    $dir = grdTree();
    Artisan::call('make:sk-domain', grdArgs('SkGenClub/Student'));
    Artisan::call('make:sk-domain', grdArgs('SkGenGone/Student')); // finds both paths taken

    $config = $dir.'/config/permission-resources.php';
    file_put_contents($config, str_replace("'sk_gen_gone_students' => null, // all abilities", "'sk_gen_gone_students' => ['read'],", file_get_contents($config)));

    Artisan::call('remove:sk-domain', ['name' => 'SkGenGone/Student', '--force' => true]);

    expect(Artisan::output())->toContain('Kept app/Policies/StudentPolicy.php')->toContain('Kept database/seeders/StudentSeeder.php')
        ->toContain("still names 'sk_gen_gone_students'")
        ->and(file_exists($dir.'/app/Policies/StudentPolicy.php'))->toBeTrue()
        ->and(file_exists($dir.'/tests/Feature/SkGenGone/StudentTest.php'))->toBeFalse()
        ->and(file_exists($dir.'/tests/Feature/SkGenClub/StudentTest.php'))->toBeTrue()
        ->and(file_get_contents($config))->toContain("'sk_gen_gone_students' => ['read'],")->toContain("'sk_gen_club_students' => null");
});

it('leaves a hand-written entry of the same name in another section alone', function () {
    $dir = grdTree();
    $config = $dir.'/config/permission-resources.php';
    file_put_contents($config, str_replace(
        ["    'sub_resources' => [\n", "        'groups' => [\n"],
        ["    'sub_resources' => [\n        'sk_gen_lefts' => null,\n", "        'groups' => [\n            'sk_gen_lefts' => ['en' => 'Mine', 'tr' => 'Benim'],\n"],
        file_get_contents($config),
    ));
    $before = file_get_contents($config);
    file_put_contents($config, str_replace(
        ["    'resources' => [\n        'dashboard'", "        'resources' => [\n            'users'"],
        ["    'resources' => [\n        'sk_gen_lefts' => null, // all abilities\n        'dashboard'", "        'resources' => [\n            'sk_gen_lefts' => ['en' => 'Left', 'tr' => 'Left'], // TODO: translate to Turkish\n            'users'"],
        $before,
    ));
    expect(file_get_contents($config))->not->toBe($before);

    Artisan::call('remove:sk-domain', ['name' => 'SkGenLeft', '--force' => true]);

    expect(file_get_contents($config))->toBe($before)
        ->and(Artisan::output())->toContain("still names 'sk_gen_lefts'");
});
