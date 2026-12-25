<?php

namespace App\Http\Resources\Admin\User;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => $this->full_name,
            'initials' => $this->initials,
            'email' => $this->email,
            'status' => $this->status,
            'avatar_url' => $this->avatar_url,
            'timezone' => $this->timezone,
            'email_verified_at' => to_api_date($this->email_verified_at),
            'created_at' => to_api_date($this->created_at),
            'updated_at' => to_api_date($this->updated_at),

            // Conditional: only when loaded
            'role' => $this->whenLoaded('roles', fn () => $this->roles->first()?->name),
            'role_color' => $this->whenLoaded('roles', fn () => $this->roles->first()?->color),

            // Users table only: UserPolicy also compares permissions, so
            // `users.update` alone does not say whether this row can be saved.
            $this->mergeWhen(
                $request->routeIs('*users.dtApi') && $this->resource->relationLoaded('permissions'),
                fn () => [
                    'can_update' => $request->user()->can('update', $this->resource),
                    // A system admin skips the policy; DeleteUserAction still refuses their own account.
                    'can_delete' => ! $request->user()->is($this->resource)
                        && $request->user()->can('delete', $this->resource),
                ],
            ),
        ];
    }
}
