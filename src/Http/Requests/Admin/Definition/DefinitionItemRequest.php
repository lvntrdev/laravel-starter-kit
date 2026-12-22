<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Definition;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Fields shared by creating and editing a definition entry.
 *
 * Severity and icon end up in CSS class names and in SkIcon, which renders a
 * string starting with "<svg" as markup. That was safe while only developers
 * wrote definitions; now the panel does, so only class-name characters pass.
 *
 * The route already carries check.permission:settings.update; authorize()
 * repeats it so the action stays closed if the route is ever misconfigured.
 */
abstract class DefinitionItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings.update') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $locales = sk_locale_keys() ?: [app()->getLocale()];

        $rules = [
            'labels' => ['required', 'array:'.implode(',', $locales)],
            'severity' => ['nullable', 'string', 'max:50', 'regex:/^[a-z]+(,[a-z]+)*$/'],
            'icon' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9 _\-\[\]]+$/'],
            'is_active' => ['boolean'],
        ];

        foreach ($locales as $locale) {
            $rules["labels.{$locale}"] = ['required', 'string', 'max:255'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [
            'key' => __('sk-definitions.fields.key'),
            'value' => __('sk-definitions.fields.value'),
            'severity' => __('sk-definitions.fields.severity'),
            'icon' => __('sk-definitions.fields.icon'),
            'is_active' => __('sk-definitions.fields.is_active'),
        ];

        foreach (sk_locale_keys() as $locale) {
            $attributes["labels.{$locale}"] = __('sk-definitions.fields.label').' ('.strtoupper($locale).')';
        }

        return $attributes;
    }
}
