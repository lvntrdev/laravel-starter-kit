<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Definition;

class StoreDefinitionItemRequest extends DefinitionItemRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // GET /definitions?keys=a,b splits on commas, so a key holds none.
            'key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z][A-Za-z0-9_-]*$/'],
            'value' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            ...parent::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'key.regex' => __('sk-definitions.errors.key_format'),
            'value.regex' => __('sk-definitions.errors.value_format'),
        ];
    }
}
