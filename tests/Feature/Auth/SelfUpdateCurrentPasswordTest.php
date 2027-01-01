<?php

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\UserController as ApiUserController;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\ProfileInformationUpdatedResponse;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Laravel\Fortify\Features;
use Laravel\Fortify\Http\Controllers\ProfileInformationController;
use Laravel\Fortify\Http\Responses\ProfileInformationUpdatedResponse as FortifyProfileResponse;
use Lvntr\StarterKit\Domain\Role\Queries\RoleSelectOptionsQuery;
use Lvntr\StarterKit\Domain\User\Events\UserUpdated;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function selfUpdatePassword(string $variant = 'current'): string
{
    static $passwords = [];

    return $passwords[$variant] ??= 'Aa1!'.bin2hex(random_bytes(16));
}

function selfUpdateUser(string $email = 'original@example.test'): User
{
    $user = User::query()->create([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => $email,
        'password' => selfUpdatePassword(),
        'status' => 'active',
    ]);
    $user->forceFill(['email_verified_at' => now()])->save();
    $user->assignRole('editor');

    return $user;
}

function selfUpdateUrl(string $surface, User $target): string
{
    return match ($surface) {
        'api' => '/api/v1/users/'.$target->getKey(),
        'admin' => '/users/'.$target->getKey(),
        'profile' => '/user/profile-information',
    };
}

/** @param array<string, mixed> $patch */
function selfUpdateRequest(string $surface, User $actor, User $target, array $patch, array $headers = []): TestResponse
{
    $payload = $surface === 'api' ? [] : [
        'first_name' => $target->first_name,
        'last_name' => $target->last_name,
        'email' => $target->email,
        'status' => $target->status,
        'role' => 'editor',
    ];

    // The wrong password deliberately matches a user on the other guard.
    $otherGuard = $surface === 'api' ? 'web' : 'api';
    $actorGuard = $surface === 'api' ? 'api' : 'web';
    app('auth')->guard($otherGuard)->setUser(new User(['password' => selfUpdatePassword('wrong')]));

    return test()->actingAs($actor, $actorGuard)->json(
        $surface === 'api' ? 'PATCH' : 'PUT',
        selfUpdateUrl($surface, $target),
        $patch + $payload,
        $headers,
    );
}

beforeEach(function (): void {
    $stubs = dirname(__DIR__, 3).'/stubs';
    $this->selfUpdateLoader = static function (string $class) use ($stubs): void {
        if (! str_starts_with($class, 'App\\')) {
            return;
        }
        $file = $stubs.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    };
    spl_autoload_register($this->selfUpdateLoader);

    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'auth.providers.users.model' => User::class,
        'auth.guards.api' => ['driver' => 'session', 'provider' => 'users'],
        'activitylog.enabled' => false,
        'fortify.features' => [],
        'media-library.media_model' => Media::class,
        'permission' => require dirname(__DIR__, 3).'/vendor/spatie/laravel-permission/config/permission.php',
    ]);
    app()->forgetInstance(PermissionRegistrar::class);
    Event::fake([UserUpdated::class]);

    foreach ([
        '0001_01_01_000000_create_users_table.php',
        '2026_06_11_090000_add_password_changed_at_to_users_table.php',
        '2026_08_15_100000_add_timezone_to_users_table.php',
        '2026_03_08_012102_create_permission_tables.php',
    ] as $migration) {
        (require $stubs.'/database/migrations/'.$migration)->up();
    }
    (require dirname(__DIR__, 3).'/database/migrations/2026_03_08_205445_create_media_table.php')->up();
    (require dirname(__DIR__, 3).'/database/migrations/2026_06_10_000001_add_color_to_roles_table.php')->up();

    Role::create(['name' => 'editor', 'guard_name' => 'web']);
    Role::create(['name' => 'system_admin', 'guard_name' => 'web']);
    app()->instance(RoleSelectOptionsQuery::class, new class extends RoleSelectOptionsQuery
    {
        public function get(User $user): array
        {
            return [['label' => 'Editor', 'value' => 'editor', 'color' => null]];
        }
    });

    ApiExceptionHandler::register(new Exceptions(app(ExceptionHandler::class)));
    app()->bind(UpdatesUserProfileInformation::class, UpdateUserProfileInformation::class);
    app()->bind(ProfileInformationUpdatedResponse::class, FortifyProfileResponse::class);

    Route::patch('/api/v1/users/{user}', [ApiUserController::class, 'update'])
        ->middleware(['api', 'auth:api', HandlePrecognitiveRequests::class]);
    Route::put('/users/{user}', [AdminUserController::class, 'update'])
        ->middleware(['web', 'auth:web', HandlePrecognitiveRequests::class]);
    Route::put('/user/profile-information', [ProfileInformationController::class, 'update'])
        ->middleware(['web', 'auth:web', HandlePrecognitiveRequests::class]);
});

afterEach(function (): void {
    spl_autoload_unregister($this->selfUpdateLoader);
});

it('requires the current password to replace your email', function (string $surface): void {
    $user = selfUpdateUser();
    $edit = ['email' => 'changed@example.test'];

    foreach ([[], ['current_password' => selfUpdatePassword('wrong')], ['current_password' => ['invalid']]] as $credential) {
        selfUpdateRequest($surface, $user, $user, $edit + $credential)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password')
            ->assertDontSee(selfUpdatePassword('wrong'));
        expect($user->fresh()->email)->toBe('original@example.test');
    }

    selfUpdateRequest($surface, $user, $user, $edit + ['current_password' => selfUpdatePassword()])
        ->assertStatus($surface === 'admin' ? 302 : 200)
        ->assertDontSee(selfUpdatePassword());

    expect($user->fresh()->email)->toBe('changed@example.test');
})->with(['api', 'admin', 'profile']);

it('requires the current password when setting your password', function (string $surface): void {
    $user = selfUpdateUser();
    $edit = ['password' => selfUpdatePassword('new'), 'password_confirmation' => selfUpdatePassword('new')];

    selfUpdateRequest($surface, $user, $user, $edit)->assertUnprocessable()->assertJsonValidationErrors('current_password');
    selfUpdateRequest($surface, $user, $user, $edit + ['current_password' => selfUpdatePassword('wrong')])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    expect(Hash::check(selfUpdatePassword(), $user->fresh()->password))->toBeTrue();

    selfUpdateRequest($surface, $user, $user, $edit + ['current_password' => selfUpdatePassword()])
        ->assertStatus($surface === 'admin' ? 302 : 200)
        ->assertDontSee(selfUpdatePassword())
        ->assertDontSee(selfUpdatePassword('new'));

    expect(Hash::check(selfUpdatePassword('new'), $user->fresh()->password))->toBeTrue();
    Event::assertDispatched(UserUpdated::class, fn (UserUpdated $event): bool => $event->changedFields === ['password']);
})->with(['api', 'admin']);

it('accepts a routine self edit without the current password', function (string $surface): void {
    $user = selfUpdateUser();
    $edit = ['first_name' => 'Grace', 'password' => ''];

    selfUpdateRequest($surface, $user, $user, $edit)->assertStatus($surface === 'admin' ? 302 : 200);

    expect($user->fresh()->first_name)->toBe('Grace')
        ->and(Hash::check(selfUpdatePassword(), $user->fresh()->password))->toBeTrue();
})->with(['api', 'admin', 'profile']);

it('accepts email and password updates for another user with existing permission', function (string $surface): void {
    $actor = selfUpdateUser('actor@example.test');
    $actor->assignRole('system_admin');
    $target = selfUpdateUser();
    selfUpdateRequest($surface, $actor, $target, [
        'email' => 'changed@example.test',
        'password' => selfUpdatePassword('new'),
        'password_confirmation' => selfUpdatePassword('new'),
    ])->assertStatus($surface === 'admin' ? 302 : 200);

    expect($target->fresh()->email)->toBe('changed@example.test')
        ->and(Hash::check(selfUpdatePassword('new'), $target->fresh()->password))->toBeTrue()
        ->and(Hash::check(selfUpdatePassword(), $actor->fresh()->password))->toBeTrue();
})->with(['api', 'admin']);

it('does not validate current passwords or write changes during Precognition', function (string $surface): void {
    $user = selfUpdateUser();
    foreach ([selfUpdatePassword('wrong'), selfUpdatePassword()] as $password) {
        selfUpdateRequest($surface, $user, $user, [
            'email' => 'changed@example.test',
            'current_password' => $password,
        ], ['Precognition' => 'true', 'Precognition-Validate-Only' => 'email,current_password'])
            ->assertNoContent()
            ->assertHeader('Precognition-Success', 'true');
    }

    expect($user->fresh()->email)->toBe('original@example.test');
})->with(['api', 'admin', 'profile']);

it('does not flash the submitted password on a web validation failure', function (string $surface): void {
    $user = selfUpdateUser();
    $payload = [
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => 'changed@example.test',
        'status' => 'active',
        'role' => 'editor',
        'current_password' => selfUpdatePassword('wrong'),
    ];

    $this->actingAs($user, 'web')->put(selfUpdateUrl($surface, $user), $payload)
        ->assertRedirect()
        ->assertSessionHasErrors('current_password', errorBag: $surface === 'profile' ? 'updateProfileInformation' : 'default')
        ->assertSessionMissing('_old_input.current_password');
})->with(['admin', 'profile']);

it('starts profile email verification only after confirming the current password', function (): void {
    config(['fortify.features' => [Features::emailVerification()]]);
    Notification::fake();
    $user = selfUpdateUser();

    selfUpdateRequest('profile', $user, $user, ['email' => 'changed@example.test'])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');

    expect($user->fresh()->email_verified_at)->not->toBeNull();
    Notification::assertNothingSent();

    selfUpdateRequest('profile', $user, $user, [
        'email' => 'changed@example.test',
        'current_password' => selfUpdatePassword(),
    ])->assertOk();
    expect($user->fresh()->email_verified_at)->toBeNull();
    Notification::assertSentTo($user, VerifyEmail::class);
});
