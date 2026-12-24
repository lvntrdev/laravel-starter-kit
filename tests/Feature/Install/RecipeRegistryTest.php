<?php

/*
|--------------------------------------------------------------------------
| RecipeRegistry — static observability recipe catalog
|--------------------------------------------------------------------------
|
| Pure data class: no composer/artisan command may run as a side effect of
| reading it. Each recipe declares exactly what InstallCommand (Task 2) needs
| to run `composer require` and any post-install artisan step in order.
|
*/

use Lvntr\StarterKit\Console\Support\RecipeRegistry;

it('returns every recipe keyed by its identifier', function () {
    $recipes = RecipeRegistry::all();

    expect($recipes)->toHaveKeys(['telescope', 'pulse', 'horizon', 'sentry', 'reverb', 'backup', 'socialite']);
});

it('defines the telescope recipe as a production dependency with its install step', function () {
    $recipe = RecipeRegistry::get('telescope');

    // Not --dev: telescope:install registers a provider that extends Telescope's
    // own, so a `composer install --no-dev` deploy would boot into a missing class.
    expect($recipe['composer'])->toBe('laravel/telescope')
        ->and($recipe['dev'])->toBeFalse()
        ->and($recipe['post_install'])->toBe(['telescope:install']);
});

it('defines the pulse recipe as a production dependency that publishes its migrations', function () {
    $recipe = RecipeRegistry::get('pulse');

    expect($recipe['composer'])->toBe('laravel/pulse')
        ->and($recipe['dev'])->toBeFalse()
        ->and($recipe['post_install'])->toBe(['vendor:publish --tag=pulse-migrations']);
});

it('requires no recipe to be installed as a dev-only dependency', function () {
    // A dev-only package whose post-install writes into bootstrap/providers.php
    // breaks a production `composer install --no-dev`. Keep the catalog honest.
    expect(array_column(RecipeRegistry::all(), 'dev'))->each->toBeFalse();
});

it('defines the horizon recipe as a production dependency with its install step', function () {
    $recipe = RecipeRegistry::get('horizon');

    expect($recipe['composer'])->toBe('laravel/horizon')
        ->and($recipe['dev'])->toBeFalse()
        ->and($recipe['post_install'])->toBe(['horizon:install']);
});

it('defines the sentry recipe with its config publish step', function () {
    $recipe = RecipeRegistry::get('sentry');

    expect($recipe['composer'])->toBe('sentry/sentry-laravel')
        ->and($recipe['dev'])->toBeFalse()
        ->and($recipe['post_install'])->toBe(['vendor:publish --tag=sentry-config']);
});

it('defines the reverb recipe with a non-interactive broadcasting install followed by reverb:install', function () {
    $recipe = RecipeRegistry::get('reverb');

    // --reverb answers the driver select and --without-node skips the TTY-only
    // npm step; reverb:install must run explicitly because install:broadcasting
    // skips it once laravel/reverb is already required. No --force: it would
    // overwrite an existing routes/channels.php.
    expect($recipe['composer'])->toBe('laravel/reverb')
        ->and($recipe['dev'])->toBeFalse()
        ->and($recipe['post_install'])->toBe(['install:broadcasting --reverb --without-node', 'reverb:install'])
        ->and($recipe['migrations'])->toBe([]);
});

it('defines the backup recipe with an unquoted config publish step', function () {
    $recipe = RecipeRegistry::get('backup');

    // post_install is split on whitespace without a shell, so a quoted
    // --provider="..." value would reach artisan with literal quotes.
    expect($recipe['composer'])->toBe('spatie/laravel-backup')
        ->and($recipe['dev'])->toBeFalse()
        ->and($recipe['post_install'])->toBe(['vendor:publish --tag=backup-config'])
        ->and($recipe['migrations'])->toBe([]);
});

it('defines the socialite recipe as a production dependency with nothing to run afterwards', function () {
    $recipe = RecipeRegistry::get('socialite');

    expect($recipe['composer'])->toBe('laravel/socialite')
        ->and($recipe['dev'])->toBeFalse()
        ->and($recipe['post_install'])->toBe([])
        ->and($recipe['migrations'])->toBe([]);
});

it('keeps every recipe on the exact five-key shape', function () {
    foreach (RecipeRegistry::all() as $key => $recipe) {
        expect(array_keys($recipe))->toEqualCanonicalizing(['composer', 'dev', 'label', 'post_install', 'migrations', 'npm_dev', 'files', 'installed_when'], $key);
    }
});

it('throws for an unknown recipe key', function () {
    RecipeRegistry::get('does-not-exist');
})->throws(InvalidArgumentException::class);

it('exposes a label per recipe for the multiselect prompt', function () {
    $labels = RecipeRegistry::labels();

    expect($labels)->toHaveKeys(['telescope', 'pulse', 'horizon', 'sentry', 'reverb', 'backup', 'socialite'])
        ->and($labels['telescope'])->toBeString()->not->toBeEmpty()
        ->and($labels['reverb'])->toBeString()->not->toBeEmpty()
        ->and($labels['backup'])->toBeString()->not->toBeEmpty();
});
