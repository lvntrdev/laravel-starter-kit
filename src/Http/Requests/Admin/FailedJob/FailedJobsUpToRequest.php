<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Http\Requests\Admin\FailedJob;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Retry all" and "Delete all": the highest id the admin saw, so that a job which
 * fails while the confirmation is open is left alone.
 *
 * The route already carries role:system_admin; authorize() repeats it so the
 * action stays closed if the route is ever misconfigured.
 */
class FailedJobsUpToRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasRole('system_admin');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'up_to' => ['required', 'integer', 'min:0'],
        ];
    }
}
