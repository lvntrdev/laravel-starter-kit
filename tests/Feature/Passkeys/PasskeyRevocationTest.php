<?php

/*
|--------------------------------------------------------------------------
| Which account events remove passkeys
|--------------------------------------------------------------------------
|
| Reset and own password change go through Fortify's real endpoints, so a
| missing Event::listen fails here. The app-owned Fortify actions are reduced
| to the password write. Admin edit and delete go through the shipped write
| paths (UpdateUserAction, DeleteUserAction) both controllers funnel into.
|
*/

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Fortify\Fortify;
use Lvntr\StarterKit\Domain\User\Actions\DeleteUserAction;
use Lvntr\StarterKit\Domain\User\Actions\UpdateUserAction;
use Lvntr\StarterKit\Domain\User\DTOs\UserDTO;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;

require_once __DIR__.'/PasskeyHttpTestCase.php';

uses(PasskeyHttpTestCase::class);

const PKR_PASSWORD = 'Another-Password-2!';

/** @param  array<string, mixed>  $changes */
function pkrAdminEdit(User $user, array $changes): void
{
    app(UpdateUserAction::class)->execute($user, UserDTO::fromArray($changes + [
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'status' => $user->status,
    ]));
}

beforeEach(function (): void {
    $write = new class implements ResetsUserPasswords, UpdatesUserPasswords
    {
        public function reset($user, array $input): void
        {
            $user->forceFill(['password' => $input['password']])->save();
        }

        public function update($user, array $input): void
        {
            $user->forceFill(['password' => $input['password']])->save();
        }
    };

    Fortify::resetUserPasswordsUsing($write::class);
    Fortify::updateUserPasswordsUsing($write::class);

    $this->user = $this->passkeyUser();
    $this->other = $this->passkeyUser('other@passkey.test');
    $this->passkey = $this->passkeyFor($this->user);
    $this->passkeyFor($this->other);
});

it('removes the passkeys on a password reset', function (): void {
    $this->post('/reset-password', [
        'token' => Password::broker()->createToken($this->user),
        'email' => $this->user->email,
        'password' => PKR_PASSWORD,
        'password_confirmation' => PKR_PASSWORD,
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect($this->passkeyCount($this->user))->toBe(0)
        ->and($this->passkeyCount($this->other))->toBe(1);

    $this->passkeySignIn($this->passkey)->assertUnprocessable();
    $this->assertGuest('web');
});

it('removes the passkeys when an admin edits the account', function (array $changes): void {
    Auth::setUser($this->other);

    pkrAdminEdit($this->user, $changes);

    expect($this->passkeyCount($this->user))->toBe(0)
        ->and($this->passkeyCount($this->other))->toBe(1);
})->with([
    'new password' => [['password' => PKR_PASSWORD]],
    'new password and deactivation in one save' => [['password' => PKR_PASSWORD, 'status' => 'inactive']],
]);

it('removes the passkeys on soft delete', function (): void {
    app(DeleteUserAction::class)->execute($this->user, $this->other->getKey());

    expect($this->user->trashed())->toBeTrue()
        ->and($this->passkeyCount($this->user))->toBe(0)
        ->and($this->passkeyCount($this->other))->toBe(1);
});

it('keeps the passkeys when the owner changes their own password', function (): void {
    $this->actingAs($this->user)->put('/user/password', [
        'current_password' => 'Valid-Password-1!',
        'password' => PKR_PASSWORD,
        'password_confirmation' => PKR_PASSWORD,
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(password_verify(PKR_PASSWORD, $this->user->fresh()->password))->toBeTrue()
        ->and($this->passkeyCount($this->user))->toBe(1)
        ->and($this->passkeyCount($this->other))->toBe(1);
});

it('keeps the passkeys on deactivation', function (): void {
    Auth::setUser($this->other);

    pkrAdminEdit($this->user, ['status' => 'inactive']);

    expect($this->user->fresh()->status)->not->toBe('active')
        ->and($this->passkeyCount($this->user))->toBe(1)
        ->and($this->passkeyCount($this->other))->toBe(1);
});
