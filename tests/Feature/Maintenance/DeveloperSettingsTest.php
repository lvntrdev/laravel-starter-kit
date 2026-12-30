<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

beforeEach(function (): void {
    app('router')->aliasMiddleware('role', RoleMiddleware::class);
    $this->user = User::withoutEvents(fn () => User::query()->create([
        'first_name' => 'Test', 'last_name' => 'User', 'email' => 'test@dev.example', 'password' => 'x', 'status' => 'active',
    ]));
    $this->user->forceFill(['email_verified_at' => now()])->saveQuietly();
    $this->user->assignRole(Role::findOrCreate('system_admin', 'web'));
    $this->actingAs($this->user->refresh());
    Artisan::swap(Mockery::mock(Kernel::class));
});

it('requires the system admin role for developer tools', function (): void {
    $this->user->syncRoles([]);
    Artisan::shouldReceive('call')->never();
    $this->getJson('/sk-developer/links')->assertForbidden();
    $this->postJson('/sk-developer/clear-cache')->assertForbidden();
    auth()->logout();
    $this->postJson('/sk-developer/clear-cache')->assertUnauthorized();
});

it('resolves installed tools by route name and omits unavailable panels', function (): void {
    $this->getJson('/sk-developer/links')->assertOk()
        ->assertJsonPath('data.docs', null)
        ->assertJsonPath('data.components', route('sk-components.show'))
        ->assertJsonPath('data.horizon', null);
    Route::get('custom-horizon/{view?}', fn () => '')->name('horizon.index');
    Route::get('custom-docs', fn () => '')->name('api-dock.docs');
    Route::get('monitor/{view?}', fn () => '')->name('telescope');
    Route::getRoutes()->refreshNameLookups();
    Gate::define('api-docs.read', fn (User $user) => true);
    $this->getJson('/sk-developer/links')->assertOk()
        ->assertJsonPath('data.docs', url('custom-docs'))
        ->assertJsonPath('data.horizon', url('custom-horizon'))
        ->assertJsonPath('data.telescope', url('monitor'))
        ->assertJsonPath('data.pulse', null);
});

it('only invokes the four framework cache commands', function (): void {
    foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear'] as $command) {
        Artisan::shouldReceive('call')->once()->with($command)->andReturn(0);
    }
    $this->postJson('/sk-developer/clear-cache', ['command' => 'cache:clear'])->assertOk()->assertJsonPath('success', true);
});

it('does not claim success when a cache command fails', function (): void {
    Artisan::shouldReceive('call')->once()->with('config:clear')->andReturn(1);
    $this->postJson('/sk-developer/clear-cache')->assertStatus(500)->assertJsonPath('success', false);
});
