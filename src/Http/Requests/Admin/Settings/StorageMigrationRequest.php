<?php

namespace Lvntr\StarterKit\Http\Requests\Admin\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Lvntr\StarterKit\Domain\Storage\Support\StorageDisks;

/**
 * Settings > Storage migration: `start` takes { from, to }, `verify` takes
 * { disk } — every disk one of StorageDisks::KIT. The shape follows the
 * controller method the route dispatches to, not the route name, so a
 * consumer override stub that renames the routes keeps the right rules.
 */
class StorageMigrationRequest extends FormRequest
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
        $disk = ['required', 'string', Rule::in(StorageDisks::KIT)];

        if ($this->route()?->getActionMethod() === 'verify') {
            return ['disk' => $disk];
        }

        return [
            'from' => $disk,
            'to' => [...$disk, 'different:from'],
        ];
    }
}
