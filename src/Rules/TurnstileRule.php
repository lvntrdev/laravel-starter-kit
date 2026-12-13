<?php

namespace Lvntr\StarterKit\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Http;
use Lvntr\StarterKit\Support\CaptchaProvider;

class TurnstileRule implements ValidationRule
{
    /**
     * Google reCAPTCHA siteverify endpoint, used when the server-side provider
     * is `recaptcha`. Fixed here, not configurable, so a tampered config value
     * cannot point verification at an endpoint that always says yes.
     */
    public const RECAPTCHA_VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! config('services.turnstile.enabled')) {
            return;
        }

        if (empty($value)) {
            $fail(__('sk-auth.turnstile.required'));

            return;
        }

        // Endpoint comes from the server-side provider only — never from the
        // request or from which token field the client sent.
        $verifyUrl = CaptchaProvider::current() === CaptchaProvider::RECAPTCHA
            ? self::RECAPTCHA_VERIFY_URL
            : config('services.turnstile.verify_url');

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post($verifyUrl, [
                    'secret' => config('services.turnstile.secret_key'),
                    'response' => $value,
                    'remoteip' => request()->ip(),
                ]);
        } catch (\Throwable $e) {
            report($e);
            $fail(__('sk-auth.turnstile.failed'));

            return;
        }

        if (! $response->successful() || $response->json('success') !== true) {
            $fail(__('sk-auth.turnstile.failed'));
        }
    }
}
