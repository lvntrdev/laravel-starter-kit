<?php

/*
|--------------------------------------------------------------------------
| Passkey added / deleted → one `audit` row, never the credential
|--------------------------------------------------------------------------
|
| Fired through the real dispatcher, so a missing Event::listen fails here.
| The queue is `database` on purpose: a queued listener would write nothing
| during the test, and could never load a deleted passkey later.
|
*/

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Spatie\Activitylog\Models\Activity;

if (! class_exists(User::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Models/User.php';
}

beforeEach(function (): void {
    config(['queue.default' => 'database']);

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableUuidMorphs('subject');
        $table->string('event')->nullable();
        $table->nullableUuidMorphs('causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->timestamps();
    });
});

it('writes one audit row without the credential', function (string $eventClass, string $event, string $description): void {
    $user = (new User)->forceFill(['id' => '019b0000-0000-7000-8000-000000000001', 'email' => 'ada@example.test']);
    // iCloud Keychain, one of the authenticators laravel/passkeys can name.
    $passkey = (new Passkey)->forceFill([
        'id' => 7,
        'name' => 'Laptop',
        'credential_id' => 'synthetic-credential-id',
        'credential' => ['aaguid' => 'fbfc3007-154e-4ecc-8c0b-6e020557d7bd', 'credentialPublicKey' => 'synthetic-public-key'],
    ]);
    Auth::setUser($user);

    event(new $eventClass($user, $passkey));

    $row = Activity::query()->sole();

    expect($row->log_name)->toBe('audit')
        ->and($row->event)->toBe($event)
        ->and($row->description)->toBe($description)
        ->and($row->subject_id)->toBe($user->getKey())
        ->and($row->causer_id)->toBe($user->getKey())
        ->and($row->properties->all())->toBe([
            'passkey_id' => 7,
            'name' => 'Laptop',
            'authenticator' => $passkey->authenticator,
        ])
        ->and($passkey->authenticator)->toBeString()
        ->and(json_encode($row->getAttributes()))->not->toContain('synthetic-');
})->with([
    'added' => [PasskeyRegistered::class, 'created', 'Passkey added'],
    'deleted' => [PasskeyDeleted::class, 'deleted', 'Passkey deleted'],
]);
