<?php

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Broadcast;
use Lvntr\StarterKit\Console\Commands\InstallCommand;
use Lvntr\StarterKit\Console\Support\RecipeRegistry;
use Symfony\Component\Console\Input\ArrayInput;

require_once __DIR__.'/InstallDecisionHarness.php';

/**
 * `sk:install --modules=` (Task 2's optional observability recipes) × the
 * decisions that must never reach a real `composer require` in a test run.
 *
 * InstallCommand shells out to `composer`/`php artisan <recipe>` via Symfony's
 * `Process` directly, not the `Illuminate\Support\Facades\Process` facade — so
 * `Process::fake()` fakes nothing here. What IS testable without a network call
 * is every seam installRecipes() is built from: option parsing, the unknown-key
 * guard, the two command builders, the interactive-prompt short-circuit, and
 * the dry-run summary, which reads recipeKeysFromOption() but never calls
 * installRecipes() at all (see InstallCommand::renderDryRunPlan — no Process
 * construction on that path, confirmed by reading the method).
 *
 * The one test that does call installRecipes() points it at a throwaway tree
 * holding a stand-in `composer.phar` and `artisan`, so both child processes
 * are local scripts.
 */

/**
 * An InstallCommand wired with a specific --modules= input, optionally forced
 * non-interactive the way Symfony's Application does for --no-interaction.
 *
 * @return array{0: InstallCommand, 1: OutputStyle|null}
 */
function icrCommand(array $parameters = [], bool $interactive = true): array
{
    [$command, $output] = iciCommand();

    $input = new ArrayInput($parameters, $command->getDefinition());
    $input->setInteractive($interactive);

    (new ReflectionProperty($command, 'input'))->setValue($command, $input);

    return [$command, $output];
}

it('normalizes --modules= from both repeated flags and comma-separated values', function () {
    [$command] = icrCommand(['--modules' => ['telescope', 'pulse,sentry', ' Pulse ']]);

    expect(iciInvoke($command, 'recipeKeysFromOption'))
        ->toBe(['telescope', 'pulse', 'sentry']);
});

it('returns no recipe keys when --modules= was never given', function () {
    [$command] = icrCommand();

    expect(iciInvoke($command, 'recipeKeysFromOption'))->toBe([]);
});

it('reports --modules= values that name no known recipe', function () {
    [$command] = icrCommand(['--modules' => ['telescope', 'bogus']]);

    expect(iciInvoke($command, 'unknownRecipeKeys'))->toBe(['bogus']);
});

it('reports no unknown keys when every --modules= value is a real recipe', function () {
    [$command] = icrCommand(['--modules' => ['telescope', 'pulse', 'sentry']]);

    expect(iciInvoke($command, 'unknownRecipeKeys'))->toBe([]);
});

it('prefers the --modules= selection over prompting', function () {
    [$command] = icrCommand(['--modules' => ['pulse']]);

    expect(iciInvoke($command, 'selectedRecipes'))->toBe(['pulse']);
});

it('skips the interactive prompt entirely under --no-interaction', function () {
    [$command] = icrCommand(interactive: false);

    expect(iciInvoke($command, 'promptForRecipes'))->toBe([]);
});

it('builds the composer require command for a dev-only recipe with --dev appended', function () {
    [$command] = icrCommand();

    // Synthetic: no shipped recipe is dev-only any more, but the flag branch stays.
    $recipe = ['composer' => 'vendor/dev-tool', 'dev' => true, 'label' => 'Dev tool', 'post_install' => []];

    expect(iciInvoke($command, 'recipeRequireCommand', [['composer'], $recipe]))
        ->toBe(['composer', 'require', '--dev', 'vendor/dev-tool', '--no-interaction']);
});

it('builds the composer require command for a production recipe without --dev', function () {
    [$command] = icrCommand();

    $recipe = RecipeRegistry::get('pulse');

    expect(iciInvoke($command, 'recipeRequireCommand', [['composer'], $recipe]))
        ->toBe(['composer', 'require', 'laravel/pulse', '--no-interaction']);
});

it('builds the post-install artisan command as a child php process with --no-interaction', function () {
    $dir = iciBoot();
    [$command] = icrCommand();

    expect(iciInvoke($command, 'recipeArtisanCommand', ['telescope:install']))
        ->toBe([PHP_BINARY, $dir.'/artisan', 'telescope:install', '--no-interaction']);

    iciRemove($dir);
});

it('publishes each module migration once when the recipe step runs twice', function () {
    // Stand-ins for the two child processes installRecipes() spawns, so no
    // network is involved: a composer.phar that succeeds, and an artisan that
    // publishes the way vendor:publish does — under a new date prefix each time.
    $dir = iciBoot([
        'composer.phar' => '<?php',
        'artisan' => <<<'PHP'
            <?php
            $name = in_array('telescope:install', $argv, true) ? 'create_telescope_entries_table' : 'create_pulse_tables';
            $dir = __DIR__.'/database/migrations';
            is_dir($dir) || mkdir($dir, 0700, true);
            file_put_contents(sprintf('%s/2026_01_01_%06d_%s.php', $dir, count(glob($dir.'/*')), $name), '<?php');
            PHP,
    ]);

    [$first] = icrCommand();
    [$second] = icrCommand();

    expect(iciInvoke($first, 'installRecipes', [['telescope', 'pulse']]))->toBeTrue()
        ->and(iciInvoke($second, 'installRecipes', [['telescope', 'pulse']]))->toBeTrue()
        ->and(glob($dir.'/database/migrations/*_create_telescope_entries_table.php'))->toHaveCount(1)
        ->and(glob($dir.'/database/migrations/*_create_pulse_tables.php'))->toHaveCount(1)
        // Skipped, but still reported as installed in the closing summary.
        ->and(iciProperty($second, 'installedRecipes'))->toBe(['telescope', 'pulse']);

    iciRemove($dir);
});

it('adds a recipe\'s npm dev packages to package.json, keeping versions the app already lists', function () {
    $dir = iciBoot([
        'package.json' => json_encode([
            'dependencies' => ['pusher-js' => '^8.0'],
            'devDependencies' => ['vite' => '^7.0'],
        ]),
    ]);
    [$command] = icrCommand();

    iciInvoke($command, 'addRecipeNpmDevDependencies', [['laravel-echo' => '^2.6', 'pusher-js' => '^8.4']]);

    $json = json_decode((string) file_get_contents($dir.'/package.json'), true);

    expect($json['devDependencies'])->toBe(['vite' => '^7.0', 'laravel-echo' => '^2.6'])
        ->and($json['dependencies'])->toBe(['pusher-js' => '^8.0']);

    iciRemove($dir);
});

it('writes the reverb UUID-safe channels file only when the app has none, and skips a wired recipe', function () {
    $dir = iciBoot(['config/reverb.php' => '<?php return [];']);
    [$command] = icrCommand();
    $files = RecipeRegistry::get('reverb')['files'];

    iciInvoke($command, 'copyRecipeFiles', [$files]);
    $written = (string) file_get_contents($dir.'/routes/channels.php');

    file_put_contents($dir.'/routes/channels.php', '<?php // app-owned');
    iciInvoke($command, 'copyRecipeFiles', [$files]);

    expect($written)->toContain('(string) $user->getKey() === (string) $id')
        ->and($written)->not->toContain('(int) $user')
        ->and(file_get_contents($dir.'/routes/channels.php'))->toBe('<?php // app-owned')
        ->and(iciInvoke($command, 'recipeAlreadyWired', [RecipeRegistry::get('reverb')['installed_when']]))->toBeTrue()
        ->and(iciInvoke($command, 'recipeAlreadyWired', [['config/missing.php']]))->toBeFalse();

    iciRemove($dir);
});

it('connects the notification bell to the Echo block install:broadcasting wrote, once', function () {
    $dir = iciBoot([
        'resources/js/app.ts' => <<<'TS'
            import { PermissionPlugin } from '@/plugins/permission';
            import { configureEcho } from '@laravel/echo-vue';

            configureEcho({
                broadcaster: 'reverb',
            });

            createInertiaApp({
            });
            TS,
    ]);
    [$command] = icrCommand();

    iciInvoke($command, 'connectNotificationsToEcho');
    iciInvoke($command, 'connectNotificationsToEcho');

    expect(file_get_contents($dir.'/resources/js/app.ts'))->toBe(<<<'TS'
        import { PermissionPlugin } from '@/plugins/permission';
        import { configureEcho, echo } from '@laravel/echo-vue';
        import { connectNotifications } from '@/composables/useNotifications';

        configureEcho({
            broadcaster: 'reverb',
        });

        connectNotifications(() => echo());

        createInertiaApp({
        });
        TS);

    iciRemove($dir);
});

it('authorizes the reverb user channel by exact UUID, not by integer cast', function () {
    $callback = null;
    Broadcast::shouldReceive('channel')->once()->andReturnUsing(function ($name, $cb) use (&$callback) {
        $callback = $cb;
    });

    require __DIR__.'/../../../resources/recipes/reverb/channels.php';

    $user = new class
    {
        public function getKey(): string
        {
            return '9f1c2d3e-0000-4000-8000-000000000001';
        }
    };

    // Both ids cast to int 9 — the default Laravel callback would let this through.
    expect($callback($user, '9f1c2d3e-0000-4000-8000-000000000001'))->toBeTrue()
        ->and($callback($user, '9a8b7c6d-0000-4000-8000-000000000002'))->toBeFalse();
});

it('shows the dry-run plan for --modules= without ever running a recipe command', function () {
    [$command, $output] = icrCommand(['--modules' => ['telescope']]);

    iciInvoke($command, 'renderDryRunPlan');

    expect($output->fetch())
        ->toContain('Dry run')
        ->toContain('Would install optional modules')
        ->toContain('telescope');
});

it('shows no optional-module line in the dry-run plan when --modules= was not given', function () {
    [$command, $output] = icrCommand();

    iciInvoke($command, 'renderDryRunPlan');

    expect($output->fetch())->not->toContain('Would install optional modules');
});
