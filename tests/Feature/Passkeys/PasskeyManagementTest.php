<?php

/*
|--------------------------------------------------------------------------
| Adding and deleting a passkey
|--------------------------------------------------------------------------
|
| Fortify's real routes: password confirmation, the package's owner check,
| the kit's impersonation guard and the audit listener. The registrar is a
| double, so an attestation is never verified here.
|
*/

use App\Enums\RoleEnum;
use App\Http\Controllers\ProfileController;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

if (! enum_exists(RoleEnum::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Enums/RoleEnum.php';
}

if (! class_exists(ProfileController::class)) {
    require_once dirname(__DIR__, 3).'/stubs/app/Http/Controllers/Controller.php';
    require_once dirname(__DIR__, 3).'/stubs/app/Http/Controllers/ProfileController.php';
}

/** A signed-in session that has just confirmed its password. */
function pkmConfirmed(User $user): mixed
{
    return test()->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
}

it('adds a passkey only after the password was confirmed', function (): void {
    $user = $this->passkeyUser();
    $this->actingAs($user);

    $this->getJson('/user/passkeys/options')->assertStatus(423);
    $this->postJson('/user/passkeys', $this->registrationPayload())->assertStatus(423);
    expect($this->passkeyCount($user))->toBe(0);

    pkmConfirmed($user);

    $this->getJson('/user/passkeys/options')->assertOk();
    $this->postJson('/user/passkeys', $this->registrationPayload())->assertSuccessful();
    expect($this->passkeyCount($user))->toBe(1);
});

it('deletes a passkey only after the password was confirmed', function (): void {
    $user = $this->passkeyUser();
    $passkey = $this->passkeyFor($user);

    $this->actingAs($user)->deleteJson('/user/passkeys/'.$passkey->getKey())->assertStatus(423);
    expect($this->passkeyCount($user))->toBe(1);

    pkmConfirmed($user)->deleteJson('/user/passkeys/'.$passkey->getKey())->assertSuccessful();
    expect($this->passkeyCount($user))->toBe(0);
});

it('answers 403 to deleting another user\'s passkey', function (): void {
    $user = $this->passkeyUser();
    $other = $this->passkeyUser('other@passkey.test');
    $passkey = $this->passkeyFor($other);

    pkmConfirmed($user)->deleteJson('/user/passkeys/'.$passkey->getKey())->assertForbidden();

    expect($this->passkeyCount($other))->toBe(1);
});

it('blocks adding and deleting while impersonating', function (): void {
    config(['starter-kit.impersonation' => ['enabled' => true, 'roles' => ['system_admin']]]);
    app()->register(InertiaServiceProvider::class);
    Route::getRoutes()->refreshNameLookups();

    // Testbench drops the provider's booted() append; run the real method again.
    app(HttpKernel::class);
    (new ReflectionMethod(StarterKitServiceProvider::class, 'attachImpersonationGuardMiddleware'))
        ->invoke(app()->getProvider(StarterKitServiceProvider::class), app('router'));
    expect(Route::getMiddlewareGroups()['web'])->toContain(PreventDuringImpersonation::class);

    foreach (['system_admin' => 1, 'member' => 10] as $name => $order) {
        Role::query()->create(['name' => $name, 'guard_name' => 'web', 'sort_order' => $order]);
    }

    $operator = $this->passkeyUser('root@passkey.test');
    $operator->assignRole('system_admin');
    $target = $this->passkeyUser('member@passkey.test');
    $target->assignRole('member');
    $passkey = $this->passkeyFor($target);

    $this->actingAs($operator)->post('/impersonation/'.$target->getKey())->assertRedirect();
    expect(Auth::id())->toBe($target->getKey())
        ->and(ImpersonationSession::isActive())->toBeTrue();

    // Confirmed, so that only the impersonation guard is left to refuse.
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $message = (string) __(PreventDuringImpersonation::MESSAGE_KEY);

    foreach ([
        $this->getJson('/user/passkeys/options'),
        $this->postJson('/user/passkeys', $this->registrationPayload()),
        $this->deleteJson('/user/passkeys/'.$passkey->getKey()),
    ] as $response) {
        $response->assertForbidden()->assertJsonFragment(['message' => $message]);
    }

    expect($this->passkeyCount($target))->toBe(1);
});

it('never puts the credential in an audit row or in the profile prop', function (): void {
    $user = $this->passkeyUser();
    DB::table('activity_log')->delete();
    pkmConfirmed($user);

    $this->getJson('/user/passkeys/options')->assertOk();
    $this->postJson('/user/passkeys', $this->registrationPayload())->assertSuccessful();

    // The profile prop, while the passkey still exists.
    $request = Request::create('/profile');
    $request->headers->set('X-Inertia', 'true');
    app()->instance('request', $request);
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn () => $user);

    $page = app(ProfileController::class)->index()->toResponse($request)->getContent();
    $passkeys = json_decode($page, true)['props']['passkeys'];

    expect($passkeys)->toHaveCount(1)
        ->and(array_keys($passkeys[0]))->toBe(['id', 'name', 'authenticator', 'created_at', 'last_used_at'])
        ->and($page)->not->toContain('synthetic-', 'credential');

    $this->deleteJson('/user/passkeys/'.$passkeys[0]['id'])->assertSuccessful();

    $rows = DB::table('activity_log')->where('log_name', 'audit')->orderBy('id')->get();

    expect($rows->pluck('event')->all())->toBe(['created', 'deleted'])
        ->and($rows->toJson())->not->toContain('synthetic-', 'credential');
});
