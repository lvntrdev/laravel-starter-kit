<?php

/*
|--------------------------------------------------------------------------
| Which account events remove linked social accounts
|--------------------------------------------------------------------------
|
| Reset and own password change go through Fortify's real endpoints, so a
| missing Event::listen fails here. The app-owned Fortify actions are reduced
| to the password write. Admin edit and delete go through the shipped write
| paths (UpdateUserAction, DeleteUserAction) both controllers funnel into.
| The table comes from the shipped migration.
|
*/

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Fortify\Fortify;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\User\Actions\DeleteUserAction;
use Lvntr\StarterKit\Domain\User\Actions\UpdateUserAction;
use Lvntr\StarterKit\Domain\User\DTOs\UserDTO;
use Lvntr\StarterKit\Tests\Feature\Passkeys\PasskeyHttpTestCase;

require_once dirname(__DIR__).'/Passkeys/PasskeyHttpTestCase.php';

// Bound here, not in Pest.php: other files in this directory use another base class.
uses(PasskeyHttpTestCase::class);

const SRV_PASSWORD = 'Another-Password-2!';

function srvLink(User $user, string $provider): void
{
    // Quietly: the audit entry of a new link is not what these tests are about.
    SocialAccount::query()->createQuietly([
        'user_id' => $user->getKey(),
        'provider' => $provider,
        'provider_user_id' => "{$provider}-{$user->getKey()}",
        'email' => $user->email,
    ]);
}

/** @return list<string> The providers still linked to the user. */
function srvLinks(User $user): array
{
    return DB::table('sk_social_accounts')
        ->where('user_id', $user->getKey())
        ->orderBy('provider')
        ->pluck('provider')
        ->all();
}

/** @param  array<string, mixed>  $changes */
function srvAdminEdit(User $user, array $changes): void
{
    app(UpdateUserAction::class)->execute($user, UserDTO::fromArray($changes + [
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'status' => $user->status,
    ]));
}

/** @return array<string, string> */
function srvResetPayload(User $user): array
{
    return [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => SRV_PASSWORD,
        'password_confirmation' => SRV_PASSWORD,
    ];
}

beforeEach(function (): void {
    (require dirname(__DIR__, 3).'/database/migrations/2026_12_22_130000_create_sk_social_accounts_table.php')->up();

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

    foreach ([$this->user, $this->other] as $user) {
        srvLink($user, 'github');
        srvLink($user, 'google');
    }
});

it('removes the links on a password reset', function (): void {
    $this->post('/reset-password', srvResetPayload($this->user))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(srvLinks($this->user))->toBe([])
        ->and(srvLinks($this->other))->toBe(['github', 'google']);
});

it('removes the links when an admin edits the account', function (array $changes): void {
    Auth::setUser($this->other);

    srvAdminEdit($this->user, $changes);

    expect(srvLinks($this->user))->toBe([])
        ->and(srvLinks($this->other))->toBe(['github', 'google']);
})->with([
    'new password' => [['password' => SRV_PASSWORD]],
    'new password and deactivation in one save' => [['password' => SRV_PASSWORD, 'status' => 'inactive']],
]);

it('removes the links on soft delete', function (): void {
    app(DeleteUserAction::class)->execute($this->user, $this->other->getKey());

    expect($this->user->trashed())->toBeTrue()
        ->and(srvLinks($this->user))->toBe([])
        ->and(srvLinks($this->other))->toBe(['github', 'google']);
});

it('keeps the links when the owner changes their own password', function (): void {
    $this->actingAs($this->user)->put('/user/password', [
        'current_password' => 'Valid-Password-1!',
        'password' => SRV_PASSWORD,
        'password_confirmation' => SRV_PASSWORD,
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(password_verify(SRV_PASSWORD, $this->user->fresh()->password))->toBeTrue()
        ->and(srvLinks($this->user))->toBe(['github', 'google']);
});

it('keeps the links when the owner sets their own password in the user form', function (): void {
    Auth::setUser($this->user);

    srvAdminEdit($this->user, ['password' => SRV_PASSWORD]);

    expect(password_verify(SRV_PASSWORD, $this->user->fresh()->password))->toBeTrue()
        ->and(srvLinks($this->user))->toBe(['github', 'google']);
});

it('keeps the links on deactivation', function (): void {
    Auth::setUser($this->other);

    srvAdminEdit($this->user, ['status' => 'inactive']);

    expect($this->user->fresh()->status)->not->toBe('active')
        ->and(srvLinks($this->user))->toBe(['github', 'google']);
});

it('still resets the password and finishes the revocation without the table', function (): void {
    Schema::drop('sk_social_accounts');
    $this->passkeyFor($this->user);
    Log::spy();

    $this->post('/reset-password', srvResetPayload($this->user))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(password_verify(SRV_PASSWORD, $this->user->fresh()->password))->toBeTrue()
        ->and($this->passkeyCount($this->user))->toBe(0);

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context = []): bool => ($context['credential'] ?? null) === 'social accounts',
    )->once();

    // The closing line is only written when no step threw out of the run.
    Log::shouldHaveReceived('info')->withArgs(
        fn (string $message, array $context = []): bool => $message === 'starter-kit: password was reset; credentials revoked.'
            && array_key_exists('social_accounts', $context)
            && $context['social_accounts'] === null,
    )->once();
});
