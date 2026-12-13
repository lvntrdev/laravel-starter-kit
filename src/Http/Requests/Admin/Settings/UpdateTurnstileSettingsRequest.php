<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Support\CaptchaProvider;

class UpdateTurnstileSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings.update') ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // secret_key only required when turning Turnstile on AND no stored
        // secret exists. Blank submissions otherwise mean "keep current".
        $secretRules = ['nullable', 'string', 'max:255'];
        if ($this->boolean('enabled')
            && ! $this->hasEffectiveSecret('turnstile.secret_key', 'services.turnstile.secret_key')) {
            $secretRules = ['required', ...$secretRules];
        }

        $siteKeyRules = ['required_if:enabled,true', 'nullable', 'string', 'max:255'];

        // Switching provider: the stored keys belong to the OTHER provider, so
        // both must be replaced — regardless of `enabled` and of a stored
        // secret. Keeping either one makes every verification fail and locks
        // out every login, admins included.
        if ($this->isSwitchingProvider()) {
            $secretRules = ['required', 'nullable', 'string', 'max:255'];
            $siteKeyRules = ['required', ...$siteKeyRules];

            $currentSiteKey = $this->effectiveValue('turnstile.site_key', 'services.turnstile.site_key');
            if (is_string($currentSiteKey) && $currentSiteKey !== '') {
                $siteKeyRules[] = Rule::notIn([$currentSiteKey]);
            }
        }

        return [
            'enabled' => ['required', 'boolean'],
            'provider' => ['sometimes', 'string', Rule::in(CaptchaProvider::VALUES)],
            'site_key' => $siteKeyRules,
            'secret_key' => $secretRules,
        ];
    }

    /**
     * A valid provider that differs from the one the server verifies against
     * today. An unknown value is left to the `in` rule alone.
     */
    private function isSwitchingProvider(): bool
    {
        $provider = $this->input('provider');

        return is_string($provider)
            && in_array($provider, CaptchaProvider::VALUES, true)
            && $provider !== CaptchaProvider::current();
    }

    /**
     * Mirror SettingsDefaultsQuery: DB row wins, otherwise fall back to the
     * config-backed (.env) value — so the UI's `secret_key_is_set` flag and
     * the `required` validation stay consistent when the secret lives only
     * in env.
     */
    private function hasEffectiveSecret(string $settingPath, string $configKey): bool
    {
        $value = $this->effectiveValue($settingPath, $configKey);

        return is_string($value) ? $value !== '' : $value !== null;
    }

    /**
     * The stored setting when filled, otherwise the config fallback.
     */
    private function effectiveValue(string $settingPath, string $configKey): mixed
    {
        $dbValue = app(SettingService::class)->getValue($settingPath);

        if (is_string($dbValue) ? $dbValue !== '' : $dbValue !== null) {
            return $dbValue;
        }

        return config($configKey);
    }
}
