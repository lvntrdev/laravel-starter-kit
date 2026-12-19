<?php

namespace Lvntr\StarterKit\Http\Resources\Admin\ActivityLog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Activitylog\Models\Activity;

/**
 * @mixin Activity
 *
 * The causer is reduced to what the screen prints. Serializing the model
 * itself would run its appended accessors (App\Models\User's `avatar_url`
 * lazy loads `media` for every row) and expose each of its visible columns.
 * The subject is identified by `subject_type` / `subject_id` only.
 */
class ActivityLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...$this->resource->attributesToArray(),
            'causer' => $this->causerSummary(),
        ];
    }

    /**
     * Read from the raw attributes: a causer model without a `name` column
     * (the kit's own User) must not trip the missing-attribute guard.
     *
     * @return array{id: mixed, name: mixed, email: mixed}|null
     */
    private function causerSummary(): ?array
    {
        $causer = $this->resource->causer;

        if (! $causer instanceof Model) {
            return null;
        }

        $attributes = $causer->getAttributes();

        return [
            'id' => $causer->getKey(),
            'name' => $attributes['name'] ?? null,
            'email' => $attributes['email'] ?? null,
        ];
    }
}
