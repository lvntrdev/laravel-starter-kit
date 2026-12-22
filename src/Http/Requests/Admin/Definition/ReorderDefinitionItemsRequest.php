<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Definition;

use Illuminate\Foundation\Http\FormRequest;

class ReorderDefinitionItemsRequest extends FormRequest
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
        return [
            'key' => ['required', 'string', 'max:255'],
            'values' => ['required', 'array', 'list'],
            'values.*' => ['required', 'string', 'max:255'],
        ];
    }
}
