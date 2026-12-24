<?php

use App\Http\Controllers\ProfileController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

foreach (['Models/User', 'Http/Controllers/Controller', 'Http/Controllers/ProfileController', 'Http/Middleware/HandleInertiaRequests'] as $stub) {
    if (! class_exists('App\\'.str_replace('/', '\\', $stub))) {
        require_once dirname(__DIR__, 3)."/stubs/app/{$stub}.php";
    }
}

const PASSKEY_PROPS_OWNER = '10000000-0000-0000-0000-000000000001';

/** @return array<string, mixed> The page payload the browser receives. */
function profilePageProps(): array
{
    $user = (new User)->forceFill(['id' => PASSKEY_PROPS_OWNER, 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    Auth::setUser($user);

    $request = Request::create('/profile');
    $request->headers->set('X-Inertia', 'true');

    return json_decode(app(ProfileController::class)->index()->toResponse($request)->getContent(), true)['props'];
}

/** @param array<string, mixed> $attributes */
function insertPasskey(array $attributes): void
{
    DB::table('passkeys')->insert($attributes + [
        'user_id' => PASSKEY_PROPS_OWNER,
        'credential_id' => 'credential-id-'.$attributes['id'],
        'credential' => json_encode(['publicKey' => 'stored-public-key']),
        'last_used_at' => null,
        'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-01 10:00:00',
    ]);
}

beforeEach(function (): void {
    config(['fortify.features' => ['passkeys']]);

    Schema::create('passkeys', function (Blueprint $table): void {
        $table->id();
        $table->uuid('user_id');
        $table->string('name');
        $table->string('credential_id')->unique();
        $table->json('credential');
        $table->timestamp('last_used_at')->nullable();
        $table->timestamps();
    });
});

it('sends the profile page no passkey list while the feature is off', function (): void {
    config(['fortify.features' => []]);
    Schema::drop('passkeys'); // Off must not touch the table at all.

    $props = profilePageProps();

    expect($props)->toHaveKey('passkeys')
        ->and($props['passkeys'])->toBeNull();
});

it('sends an empty list when the user has no passkey', function (): void {
    expect(profilePageProps()['passkeys'])->toBe([]);
});

it('lists only the user\'s own passkeys, newest first, without the credential', function (): void {
    insertPasskey(['id' => 1, 'name' => 'Oldest', 'last_used_at' => '2026-12-05 08:30:00']);
    insertPasskey(['id' => 2, 'name' => 'Newest', 'created_at' => '2026-12-03 10:00:00']);
    insertPasskey(['id' => 3, 'name' => 'Same second as the oldest']);
    insertPasskey(['id' => 4, 'name' => 'Someone else', 'user_id' => '20000000-0000-0000-0000-000000000002']);

    $props = profilePageProps();

    expect(array_column($props['passkeys'], 'id'))->toBe([2, 3, 1])
        ->and($props['passkeys'][2])->toBe([
            'id' => 1,
            'name' => 'Oldest',
            'authenticator' => null,
            'created_at' => '2026-12-01T10:00:00+00:00',
            'last_used_at' => '2026-12-05T08:30:00+00:00',
        ])
        ->and($props['passkeys'][0]['last_used_at'])->toBeNull()
        ->and(json_encode($props))->not->toContain('stored-public-key')->not->toContain('credential');
});

it('shares whether passkeys are on with every page', function (array $features, bool $expected): void {
    config(['fortify.features' => $features]);

    $request = Request::create('/login');
    $request->setLaravelSession(app('session.store'));

    expect(app(HandleInertiaRequests::class)->share($request)['features']['passkeys'])->toBe($expected);
})->with([
    'on' => [['passkeys'], true],
    'off' => [[], false],
]);
