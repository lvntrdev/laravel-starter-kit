<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        // Attach confirmation failures to the repeated field and keep the shared password rules.
        $passwordRules = array_filter($this->passwordRules(), static fn ($rule): bool => $rule !== 'confirmed');

        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => $passwordRules,
            'password_confirmation' => ['required_with:password', 'same:password'],
        ], [
            'current_password.current_password' => __('The provided password does not match your current password.'),
        ])->validateWithBag('updatePassword');

        $user->forceFill([
            'password' => $input['password'],
        ])->save();
    }
}
