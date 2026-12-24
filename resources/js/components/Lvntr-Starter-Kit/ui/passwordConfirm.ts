import { trans } from 'laravel-vue-i18n';
import { ApiError } from '@/composables/useApi';

/**
 * What to tell the user when a password check, or a request behind one, fails.
 *
 * Laravel's own 419 and 429 texts are not translated; a 403 carries the kit's
 * message (blocked while signed in as someone else).
 */
export function protectedRequestMessage(error: unknown): string {
    const status = error instanceof ApiError ? error.status : undefined;
    if (status === 429) return trans('sk-profile.linked_accounts_throttled');
    if (status === 419) return trans('sk-profile.linked_accounts_expired');
    if (status === 403 && error instanceof ApiError && error.body.message) return error.body.message;

    return trans('sk-profile.linked_accounts_failed');
}
