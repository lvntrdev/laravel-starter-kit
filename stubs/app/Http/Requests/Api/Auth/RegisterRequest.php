<?php

namespace App\Http\Requests\Api\Auth;

use App\Exceptions\ApiException;
use App\Models\Setting;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Validation rules for user registration via API.
 */
class RegisterRequest extends FormRequest
{
    /**
     * Refused here as well as in RegisterUserAction: authorize() runs before
     * the rules, so a closed registration cannot be used to ask which emails
     * exist (`unique:users`).
     */
    public function authorize(): bool
    {
        if ((string) Setting::getValue('auth.registration', '1') !== '1') {
            throw ApiException::forbidden('Registration is currently disabled.');
        }

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }
}
