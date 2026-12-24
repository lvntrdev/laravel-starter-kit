<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;

class UpdateSocialLoginSettingsRequest extends FormRequest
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
        $rules = [
            'microsoft_tenant' => ['nullable', 'string', 'max:253', 'regex:'.SocialProviders::MICROSOFT_TENANT_PATTERN],
        ];

        foreach (SocialProviders::keys() as $key) {
            $enabled = $this->boolean("{$key}_enabled");

            // A blank secret means "keep current", so it is only required when
            // the provider is switched on and nothing is stored.
            $secretRequired = $enabled && ! $this->hasStoredSecret($key);

            $rules["{$key}_enabled"] = ['required', 'boolean'];
            $rules["{$key}_client_id"] = [$enabled ? 'required' : 'nullable', 'string', 'max:255'];
            $rules["{$key}_client_secret"] = [$secretRequired ? 'required' : 'nullable', 'string', 'max:255'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach (SocialProviders::keys() as $key) {
            $label = SocialProviders::label($key);

            $attributes["{$key}_enabled"] = $label;
            $attributes["{$key}_client_id"] = $label.' '.__('sk-api-clients.fields.client_id');
            $attributes["{$key}_client_secret"] = $label.' '.__('sk-api-clients.fields.client_secret');
        }

        return $attributes;
    }

    private function hasStoredSecret(string $key): bool
    {
        return filled(app(SettingService::class)->getValue(SocialProviders::SETTINGS_GROUP.".{$key}_client_secret"));
    }
}
