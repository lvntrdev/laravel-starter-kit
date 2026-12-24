<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Settings;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Lvntr\StarterKit\Domain\Setting\DTOs\SystemBannerSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\SystemBanner;

class UpdateSystemBannerSettingsRequest extends FormRequest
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
        return [
            'enabled' => ['required', 'boolean'],
            'message' => [$this->boolean('enabled') ? 'required' : 'nullable', 'string', 'max:500'],
            'severity' => ['required', Rule::in(SystemBanner::SEVERITIES)],
            'dismissible' => ['required', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
        ];
    }

    /**
     * Not the `after` rule: it reads a time without an offset in the app
     * timezone, but such a time is stored as display time.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['starts_at', 'ends_at']) || ! $this->filled(['starts_at', 'ends_at'])) {
                return;
            }

            $startsAt = SystemBannerSettingsDTO::toUtc($this->input('starts_at'));

            // Both are ISO-8601 in UTC, so text order is time order.
            if (SystemBannerSettingsDTO::toUtc($this->input('ends_at')) <= $startsAt) {
                $validator->errors()->add('ends_at', __('validation.after', [
                    'attribute' => $this->attributes()['ends_at'],
                    'date' => $this->attributes()['starts_at'],
                ]));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'message' => __('sk-setting.system_banner.message'),
            'severity' => __('sk-setting.system_banner.severity'),
            'starts_at' => __('sk-setting.system_banner.starts_at'),
            'ends_at' => __('sk-setting.system_banner.ends_at'),
        ];
    }
}
