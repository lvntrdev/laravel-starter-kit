<?php

namespace App\Http\Requests\Admin\Role;

use App\Domain\Role\Queries\HoldsRolePermissionsQuery;
use App\Enums\RoleEnum;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation rules for updating an existing role in admin panel.
 */
class UpdateRoleRequest extends FormRequest
{
    /**
     * Users can only update roles below their own hierarchy level (higher sort_order).
     * system_admin bypasses this check via Gate::before.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $role = $this->route('role');

        if ($user->hasRole(RoleEnum::SystemAdmin)) {
            return true;
        }

        $userMinSortOrder = $user->roles->min('sort_order');

        // Actor has no role at all (e.g. direct-permission user) — they must
        // not be able to update any role. Casting null → 0 would let them
        // update every role including system_admin.
        if ($userMinSortOrder === null) {
            return false;
        }

        return $role->sort_order > (int) $userMinSortOrder;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_]+$/', Rule::unique('roles')->ignore($this->route('role')), $this->keepsNameOfStrongerRole(...)],
            'display_name' => ['required', 'array'],
            'display_name.*' => ['required', 'string', 'max:255'],
            'group' => ['nullable', 'string', 'max:255'],
            'color' => ['required', 'string', Rule::in(StoreRoleRequest::TAG_COLORS)],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ];
    }

    /**
     * Code may address a role by name, so a rename can cut its users off. For a
     * role that holds more than the actor does, only the name is locked; the
     * permissions the actor lacks are kept in validated().
     */
    private function keepsNameOfStrongerRole(string $attribute, mixed $value, Closure $fail): void
    {
        $role = $this->route('role');

        if ($value !== $role->name && ! app(HoldsRolePermissionsQuery::class)->check($this->user(), $role)) {
            $fail(__('sk-role.errors.stronger_role_name'));
        }
    }

    /**
     * Human-readable attribute names — per-locale display_name keys would
     * otherwise surface as raw "display_name.en" in validation messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [
            'name' => __('validation.attributes.role_name'),
            'color' => __('sk-role.color'),
        ];

        foreach (array_keys(config('app.languages', [])) as $locale) {
            $attributes["display_name.{$locale}"] = __('validation.attributes.display_name').' ('.strtoupper($locale).')';
        }

        return $attributes;
    }

    /**
     * Non-system_admin users can only assign permissions they themselves possess.
     * Permissions outside the user's scope are preserved as-is on the role.
     *
     * @return array<string, mixed>
     */
    public function validated($key = null, $default = null): mixed
    {
        $data = parent::validated($key, $default);

        if ($key !== null) {
            return $data;
        }

        $user = $this->user();

        if (! $user->hasRole(RoleEnum::SystemAdmin)) {
            $userPermissions = $user->getAllPermissions()->pluck('name')->all();
            $role = $this->route('role');
            $currentRolePermissions = $role->permissions->pluck('name')->all();

            // Only keep submitted permissions the user actually owns
            $controlledSubmitted = array_intersect($data['permissions'] ?? [], $userPermissions);

            // Preserve permissions outside the user's scope
            $outsideScope = array_diff($currentRolePermissions, $userPermissions);

            $data['permissions'] = array_values(array_unique(array_merge($controlledSubmitted, $outsideScope)));
        }

        return $data;
    }
}
