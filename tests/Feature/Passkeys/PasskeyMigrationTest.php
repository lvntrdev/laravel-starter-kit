<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lvntr\StarterKit\Tests\DatabaseTestCase;

uses(DatabaseTestCase::class);

function passkeysMigration(): Migration
{
    return require __DIR__.'/../../../database/migrations/2026_12_22_120000_create_passkeys_table.php';
}

it('creates the columns laravel/passkeys uses and drops its own table again', function (): void {
    passkeysMigration()->up();

    $package = file_get_contents(__DIR__.'/../../../vendor/laravel/passkeys/database/migrations/'
        .basename(glob(__DIR__.'/../../../vendor/laravel/passkeys/database/migrations/*.php')[0]));
    preg_match_all('/\$table->(?:string|json|timestamp)\(\'(\w+)\'/', $package, $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(Schema::getColumnListing('passkeys'))
        ->toEqualCanonicalizing(['id', 'user_id', 'created_at', 'updated_at', ...$matches[1]]);

    passkeysMigration()->down();

    expect(Schema::hasTable('passkeys'))->toBeFalse();
});

it('neither rebuilds nor drops a table the app created itself', function (): void {
    // The shape laravel/passkeys publishes, whatever the app named its migration.
    Schema::create('passkeys', function (Blueprint $table): void {
        $table->id();
        $table->string('credential_id')->unique();
    });

    passkeysMigration()->up();
    passkeysMigration()->down();

    expect(Schema::getColumnListing('passkeys'))->toBe(['id', 'credential_id']);
});
