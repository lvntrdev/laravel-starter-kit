<?php

namespace Lvntr\StarterKit\Tests\Feature\Passkeys;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Passkeys\PasskeysServiceProvider;
use Lvntr\StarterKit\Tests\TestCase;

/** Boots Fortify for real, before the kit's provider, so its own boot() builds the routes. */
abstract class PasskeyRoutesTestCase extends TestCase
{
    /** @var class-string */
    public static string $userModel = User::class;

    /** Stored `auth.passkeys`; null leaves the row out. */
    public static ?string $setting = null;

    /** False boots without a settings table. */
    public static bool $settingsTable = true;

    /** @var array<string, mixed> Config the gate finds when it runs. */
    public static array $config = [];

    protected function getPackageProviders($app): array
    {
        return [PasskeysServiceProvider::class, FortifyServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    /** Testbench calls this after every register() and before the booting callbacks, where the gate runs. */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', self::$userModel);
        $app['config']->set(self::$config);

        // Boots after the kit's provider, like the app's own FortifyServiceProvider.
        $app->register(new class($app) extends ServiceProvider
        {
            public function boot(): void
            {
                config(['fortify.home' => '/dashboard']);
            }
        });

        if (! self::$settingsTable) {
            return;
        }

        $app['db']->connection()->getSchemaBuilder()->create('settings', function (Blueprint $table): void {
            $table->string('group');
            $table->string('key');
            $table->text('value')->nullable();
        });

        if (self::$setting !== null) {
            $app['db']->table('settings')->insert(['group' => 'auth', 'key' => 'passkeys', 'value' => self::$setting]);
        }
    }

    protected function tearDown(): void
    {
        self::$userModel = User::class;
        self::$setting = null;
        self::$settingsTable = true;
        self::$config = [];

        parent::tearDown();
    }
}
